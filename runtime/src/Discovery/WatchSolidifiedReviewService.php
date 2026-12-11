<?php
namespace CryptoPaymentRuntime\Discovery;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\SolidifiedReceiptInspector;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Finality/complete-log receipt audit. Its strongest outcome is still
 * 'solidified_review_only', NEVER an authorization to fulfill an order.
 */
final class WatchSolidifiedReviewService {
    public function __construct(
        private readonly PDO $pdo,
        private readonly SqliteIncomingTransferCorrelator $correlator,
        private readonly SolidifiedReceiptInspector $inspector
    ) {}

    /** @return array{reviewed:int,solidified_review_only:int,manual_review:int,retryable:int,skipped:int} */
    public function run(DateTimeImmutable $now,int $limit=10):array {
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Review limit must be 1..100.');
        if($this->pdo->inTransaction())throw new \RuntimeException('Do not call a provider under a SQLite transaction.');
        $nowUtc=$now->setTimezone(new DateTimeZone('UTC'));
        $iso=$nowUtc->format(DATE_ATOM);
        $select=$this->pdo->prepare(
            "SELECT o.event_id FROM watch_observations o
             JOIN watch_receipt_reviews r ON r.event_id=o.event_id
             LEFT JOIN watch_solidified_reviews s ON s.event_id=o.event_id
             WHERE o.chain_code='TRON' AND o.token_code='USDT'
               AND o.correlation_status='matched_pending_verification'
               AND o.matched_payment_id IS NOT NULL
               AND r.status='verified_review_only'
               AND (s.event_id IS NULL
                    OR (s.status='retryable' AND s.next_attempt_at<=:now AND s.attempts<8))
             ORDER BY o.first_seen_at ASC,o.event_id ASC LIMIT :limit"
        );
        $select->bindValue(':now',$iso,PDO::PARAM_STR);
        $select->bindValue(':limit',$limit,PDO::PARAM_INT);
        $select->execute();
        $ids=$select->fetchAll(PDO::FETCH_COLUMN);
        $stats=array('reviewed'=>0,'solidified_review_only'=>0,'manual_review'=>0,'retryable'=>0,'skipped'=>0);
        foreach($ids as $id) {
            $before=$this->snapshot((string)$id);
            if($before===null) {$stats['skipped']++;continue;}
            $candidate=$this->candidate($before['observation']);
            try {
                // The independent full receipt and solidified state are
                // fetched WITHOUT any database transaction or payment lock.
                $result=$this->inspector->inspect($candidate);
                if(!is_array($result)
                    || !in_array((string)($result['status']??''),array(
                        'solidified_review_only','manual_review','retryable'
                    ),true)
                    || !is_string($result['reason']??null)
                    || $result['reason']===''||strlen($result['reason'])>160) {
                    $result=array('status'=>'retryable','reason'=>'invalid_solidified_inspector_result');
                }
                if($result['status']==='solidified_review_only') {
                    $blockTime=$result['block_time']??null;
                    $blockNumber=$result['block_number']??null;
                    $utc=new DateTimeZone('UTC');
                    $dt=is_string($blockTime)
                        ?DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$blockTime,$utc):false;
                    if(!is_int($blockNumber)||$blockNumber<=0||$dt===false
                       ||$dt->format('Y-m-d H:i:s')!==$blockTime
                       ||$dt->getTimestamp()!==intdiv($candidate->blockTimestampMilliseconds,1000)) {
                        $result=array('status'=>'manual_review','reason'=>'solidified_inspector_block_proof_invalid');
                    }
                }
            } catch(\Throwable $e) {
                $result=array('status'=>'retryable','reason'=>'solidified_inspector_unavailable');
            }

            if (!$this->pdo->beginTransaction()) {
                throw new \RuntimeException('Could not begin solidified review transaction.');
            }
            try {
                // Acquire the same immediate write reservation without
                // losing PDO commit/rollback and inTransaction tracking.
                $this->pdo->exec('UPDATE watch_solidified_reviews SET status=status WHERE 1=0');
                $after=$this->snapshot((string)$id);
                if($after===null||!hash_equals(
                    hash('sha256',serialize($before)),hash('sha256',serialize($after))
                )||$this->alreadyFinished((string)$id,$iso)) {
                    $this->pdo->rollBack();
                    $stats['skipped']++;
                    continue;
                }
                $o=$after['observation'];
                // Independent correlation is recomputed under the write lock,
                // including replay ownership and current invoice eligibility.
                $check=$this->correlator->correlate($candidate);
                if($check['status']!=='matched_pending_verification'
                    ||$check['payment_id']!==(string)$o['matched_payment_id']
                    ||$check['invoice_id']!==(string)$after['payment']['invoice_id']
                    ||$this->otherEventsShareHash($candidate,(string)$id)) {
                    $result=array('status'=>'manual_review','reason'=>'locked_receipt_attribution_changed');
                }
                // This is still not a settlement authorization: amount, block
                // logs and finality must be checked yet again when designing
                // the future payment state-transition command.
                $attempts=$this->previousAttempts((string)$id)+1;
                $next=null;
                if($result['status']==='retryable') {
                    if($attempts>=8) {
                        $result=array('status'=>'manual_review','reason'=>'solidified_retry_limit_reached');
                    } else {
                        $next=$nowUtc->modify('+'.min(3600,60*(2**min($attempts-1,6))).' seconds')->format(DATE_ATOM);
                    }
                }
                $status=(string)$result['status'];
                $write=$this->pdo->prepare(
                    'INSERT INTO watch_solidified_reviews(event_id,status,reason,inspected_payment_id,
                     checked_at,attempts,next_attempt_at,solidified_block_number,solidified_block_time)
                     VALUES(:id,:status,:reason,:payment,:checked,:attempts,:next,:number,:time)
                     ON CONFLICT(event_id) DO UPDATE SET status=excluded.status,reason=excluded.reason,
                     inspected_payment_id=excluded.inspected_payment_id,checked_at=excluded.checked_at,
                     attempts=excluded.attempts,next_attempt_at=excluded.next_attempt_at,
                     solidified_block_number=excluded.solidified_block_number,
                     solidified_block_time=excluded.solidified_block_time'
                );
                $write->execute(array(
                    ':id'=>$id,':status'=>$status,':reason'=>$result['reason'],
                    ':payment'=>$status==='solidified_review_only'?(string)$o['matched_payment_id']:null,
                    ':checked'=>$iso,':attempts'=>$attempts,':next'=>$next,
                    ':number'=>$status==='solidified_review_only'?(int)($result['block_number']??0):null,
                    ':time'=>$status==='solidified_review_only'?(string)($result['block_time']??''):null,
                ));
                $this->pdo->commit();
                $stats['reviewed']++;
                $stats[$status]++;
            } catch(\Throwable $e) {
                if($this->pdo->inTransaction())$this->pdo->rollBack();
                throw $e;
            }
        }
        return $stats;
    }

    private function snapshot(string $eventId):?array {
        $q=$this->pdo->prepare('SELECT * FROM watch_observations WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));$o=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($o)||$o['correlation_status']!=='matched_pending_verification'
           ||!is_string($o['matched_payment_id'])||$o['matched_payment_id']==='')return null;
        $q=$this->pdo->prepare('SELECT * FROM watch_receipt_reviews WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));$receipt=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($receipt)||$receipt['status']!=='verified_review_only'
            ||(string)$receipt['inspected_payment_id']!==$o['matched_payment_id'])return null;
        $q=$this->pdo->prepare('SELECT * FROM payments WHERE payment_id=:id LIMIT 1');
        $q->execute(array(':id'=>$o['matched_payment_id']));$payment=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($payment))return null;
        return array('observation'=>$o,'receipt'=>$receipt,'payment'=>$payment);
    }

    private function candidate(array $o):IncomingTransferCandidate {
        return new IncomingTransferCandidate(
            (string)$o['chain_code'],(string)$o['token_code'],(string)$o['transaction_hash'],
            (string)$o['sender_hex'],(string)$o['receiver_hex'],(string)$o['contract_hex'],
            (string)$o['amount_raw'],(int)$o['block_timestamp_ms']
        );
    }

    private function otherEventsShareHash(IncomingTransferCandidate $candidate,string $eventId):bool {
        $q=$this->pdo->prepare(
            'SELECT 1 FROM watch_observations WHERE chain_code=:chain AND transaction_hash=:hash AND event_id<>:id LIMIT 1'
        );
        $q->execute(array(':chain'=>$candidate->chainCode,':hash'=>strtolower($candidate->transactionHash),':id'=>$eventId));
        return $q->fetchColumn()!==false;
    }

    private function alreadyFinished(string $eventId,string $now):bool {
        $q=$this->pdo->prepare('SELECT status,next_attempt_at,attempts FROM watch_solidified_reviews WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($r))return false;
        return $r['status']!=='retryable'||(int)$r['attempts']>=8
            ||$r['next_attempt_at']===null||(string)$r['next_attempt_at']>$now;
    }

    private function previousAttempts(string $eventId):int {
        $q=$this->pdo->prepare('SELECT attempts FROM watch_solidified_reviews WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));$x=$q->fetchColumn();
        return $x===false?0:(int)$x;
    }
}
