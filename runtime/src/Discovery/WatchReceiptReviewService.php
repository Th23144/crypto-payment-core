<?php
namespace CryptoPaymentRuntime\Discovery;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Chain\VerificationResult;
use CryptoPaymentCore\Payment\VerificationDisposition;
use CryptoPaymentCore\Payment\VerificationPolicy;
use CryptoPaymentCore\Support\DecimalInteger;
use CryptoPaymentCore\Tron\AddressCodec;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Reviews previously discovered TRON receipts through an independent verifier
 * and atomically rechecks current invoice ownership. This is intentionally
 * NOT settlement; the verified result remains review-only until full receipt
 * event uniqueness/finality and the separate settlement gate are implemented.
 *
 * Provider I/O occurs OUTSIDE the SQLite write transaction.
 */
final class WatchReceiptReviewService {
    public function __construct(
        private readonly PDO $pdo,
        private readonly SqliteIncomingTransferCorrelator $correlator,
        private readonly ChainVerifier $verifier
    ) {}

    /** @return array{reviewed:int,verified_review_only:int,manual_review:int,retryable:int,skipped:int} */
    public function run(DateTimeImmutable $now, int $limit=10):array {
        if($limit<1||$limit>100)throw new \InvalidArgumentException('Review limit must be 1..100.');
        if($this->pdo->inTransaction())throw new \RuntimeException('No provider requests within a SQLite transaction.');
        $nowUtc=$now->setTimezone(new DateTimeZone('UTC'));
        $ts=$nowUtc->format(DATE_ATOM);
        $q=$this->pdo->prepare(
            "SELECT o.event_id FROM watch_observations o
             LEFT JOIN watch_receipt_reviews r ON r.event_id=o.event_id
             WHERE o.chain_code='TRON' AND o.token_code='USDT'
               AND o.correlation_status='matched_pending_verification'
               AND o.matched_payment_id IS NOT NULL
               AND (r.event_id IS NULL
                    OR (r.status='retryable' AND r.next_attempt_at<=:now AND r.attempts<8))
             ORDER BY o.first_seen_at ASC,o.event_id ASC LIMIT :limit"
        );
        $q->bindValue(':now',$ts,PDO::PARAM_STR);
        $q->bindValue(':limit',$limit,PDO::PARAM_INT);
        $q->execute();
        $ids=$q->fetchAll(PDO::FETCH_COLUMN);
        $stats=array('reviewed'=>0,'verified_review_only'=>0,'manual_review'=>0,'retryable'=>0,'skipped'=>0);
        foreach($ids as $id) {
            $before=$this->readSnapshot((string)$id);
            if($before===null) {$stats['skipped']++;continue;}
            $candidate=$this->candidate($before['observation']);
            $payment=$before['payment'];
            if($payment===null) {$stats['skipped']++;continue;}

            // No lock around remote verification. Existing ChainVerifier is
            // independent of account-history discovery, but its positive
            // result is NOT evidence that every Transfer event was inspected.
            try {
                $verification=$this->verifier->verify(new VerificationRequest(
                    $candidate->transactionHash,
                    (string)$payment['receiver_address'],
                    (string)$payment['expected_amount_raw'],
                    (new DateTimeImmutable((string)$payment['created_at'],new DateTimeZone('UTC')))
                        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')
                ));
                $decision=$this->classify($candidate,$verification);
            } catch(\Throwable $e) {
                $decision=array('status'=>'retryable','reason'=>'independent_verifier_unavailable','block_time'=>null);
            }

            // Track the transaction in PDO, then reserve SQLite's writer
            // before re-reading observations, assignments and payment state.
            if (!$this->pdo->beginTransaction()) {
                throw new \RuntimeException('Could not begin receipt review transaction.');
            }
            try {
                $this->pdo->exec('UPDATE watch_receipt_reviews SET status=status WHERE 1=0');
                $after=$this->readSnapshot((string)$id);
                if($after===null || !$this->sameSnapshot($before,$after)
                    || $this->alreadyReviewed((string)$id,$ts)) {
                    $this->pdo->rollBack();
                    $stats['skipped']++;
                    continue;
                }
                $obs=$after['observation'];
                $current=$this->correlator->correlate($candidate);
                if($current['status']!=='matched_pending_verification'
                    || $current['payment_id']!==(string)$obs['matched_payment_id']
                    || $current['invoice_id']!==(string)$after['payment']['invoice_id']) {
                    $decision=array('status'=>'manual_review','reason'=>'locked_invoice_correlation_changed','block_time'=>null);
                }
                if($this->otherEventsShareHash($candidate->chainCode,$candidate->transactionHash,(string)$id)) {
                    $decision=array('status'=>'manual_review','reason'=>'transaction_contains_multiple_observations','block_time'=>null);
                }
                $attempts=$this->priorAttempts((string)$id)+1;
                $next=null;
                if($decision['status']==='retryable') {
                    if($attempts>=8) {
                        $decision=array('status'=>'manual_review','reason'=>'provider_retry_limit_reached','block_time'=>null);
                    } else {
                        $delay=min(3600,60*(2**min($attempts-1,6)));
                        $next=$nowUtc->modify('+'.$delay.' seconds')->format(DATE_ATOM);
                    }
                }
                $write=$this->pdo->prepare(
                    'INSERT INTO watch_receipt_reviews(event_id,status,reason,inspected_payment_id,checked_at,attempts,next_attempt_at,verified_block_time)
                     VALUES(:id,:status,:reason,:payment,:checked,:attempts,:next,:block)
                     ON CONFLICT(event_id) DO UPDATE SET status=excluded.status,reason=excluded.reason,
                     inspected_payment_id=excluded.inspected_payment_id,checked_at=excluded.checked_at,
                     attempts=excluded.attempts,next_attempt_at=excluded.next_attempt_at,
                     verified_block_time=excluded.verified_block_time'
                );
                $write->execute(array(
                    ':id'=>$id,':status'=>$decision['status'],':reason'=>$decision['reason'],
                    ':payment'=>$decision['status']==='verified_review_only'?(string)$obs['matched_payment_id']:null,
                    ':checked'=>$ts,':attempts'=>$attempts,':next'=>$next,
                    ':block'=>$decision['block_time'],
                ));
                $this->pdo->commit();
                $stats['reviewed']++;
                $stats[$decision['status']]++;
            } catch(\Throwable $e) {
                if($this->pdo->inTransaction())$this->pdo->rollBack();
                throw $e;
            }
        }
        return $stats;
    }

    private function readSnapshot(string $eventId):?array {
        $q=$this->pdo->prepare('SELECT * FROM watch_observations WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));$o=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($o)||$o['correlation_status']!=='matched_pending_verification'
            ||!is_string($o['matched_payment_id'])||$o['matched_payment_id']==='')return null;
        $p=$this->pdo->prepare('SELECT * FROM payments WHERE payment_id=:id LIMIT 1');
        $p->execute(array(':id'=>$o['matched_payment_id']));
        $payment=$p->fetch(PDO::FETCH_ASSOC);
        return array('observation'=>$o,'payment'=>is_array($payment)?$payment:null);
    }

    private function sameSnapshot(array $a,array $b):bool {
        return hash_equals(
            hash('sha256',serialize($a)),
            hash('sha256',serialize($b))
        );
    }

    private function candidate(array $o):IncomingTransferCandidate {
        return new IncomingTransferCandidate(
            (string)$o['chain_code'],(string)$o['token_code'],
            (string)$o['transaction_hash'],(string)$o['sender_hex'],
            (string)$o['receiver_hex'],(string)$o['contract_hex'],
            (string)$o['amount_raw'],(int)$o['block_timestamp_ms']
        );
    }

    private function classify(IncomingTransferCandidate $candidate,VerificationResult $result):array {
        if(!$result->isOk()) {
            $disposition=VerificationPolicy::classify($result);
            return array(
                'status'=>$disposition===VerificationDisposition::RETRYABLE?'retryable':'manual_review',
                'reason'=>$disposition===VerificationDisposition::RETRYABLE?'chain_provider_retryable':'chain_proof_not_accepted',
                'block_time'=>null
            );
        }
        $data=$result->toArray();
        $raw=(string)($data['amount_raw']??'');
        $time=$data['block_timestamp']??null;
        $utc=new DateTimeZone('UTC');
        $block=is_string($time)?DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$time,$utc):false;
        $observedSeconds=intdiv($candidate->blockTimestampMilliseconds,1000);
        $valid=$block!==false && $block->format('Y-m-d H:i:s')===$time
            && $block->getTimestamp()===$observedSeconds
            && AddressCodec::normalizeToHex((string)($data['from_address']??''))===AddressCodec::normalizeToHex($candidate->fromAddress)
            && AddressCodec::normalizeToHex((string)($data['to_address']??''))===AddressCodec::normalizeToHex($candidate->toAddress)
            && preg_match('/^[0-9]+$/D',$raw)===1
            && DecimalInteger::compare($raw,$candidate->amountRaw)===0;
        if(!$valid) {
            return array('status'=>'manual_review','reason'=>'history_vs_receipt_mismatch','block_time'=>null);
        }
        return array(
            'status'=>'verified_review_only',
            'reason'=>'independent_verification_needs_full_receipt_uniqueness_and_finality',
            'block_time'=>$block->format(DATE_ATOM)
        );
    }

    private function otherEventsShareHash(string $chain,string $hash,string $eventId):bool {
        $q=$this->pdo->prepare(
            'SELECT 1 FROM watch_observations WHERE chain_code=:chain AND transaction_hash=:hash AND event_id<>:id LIMIT 1'
        );
        $q->execute(array(':chain'=>$chain,':hash'=>$hash,':id'=>$eventId));
        return $q->fetchColumn()!==false;
    }

    private function alreadyReviewed(string $eventId,string $now):bool {
        $q=$this->pdo->prepare('SELECT status,next_attempt_at,attempts FROM watch_receipt_reviews WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));$r=$q->fetch(PDO::FETCH_ASSOC);
        if(!is_array($r))return false;
        return $r['status']!=='retryable'||(int)$r['attempts']>=8
            ||$r['next_attempt_at']===null||(string)$r['next_attempt_at']>$now;
    }

    private function priorAttempts(string $eventId):int {
        $q=$this->pdo->prepare('SELECT attempts FROM watch_receipt_reviews WHERE event_id=:id LIMIT 1');
        $q->execute(array(':id'=>$eventId));
        $r=$q->fetchColumn();
        return $r===false?0:(int)$r;
    }
}
