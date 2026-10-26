<?php
namespace CryptoPaymentRuntime\Discovery;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Chain\IncomingTransferPage;
use CryptoPaymentCore\Chain\IncomingTransferScan;
use CryptoPaymentCore\Tron\AddressCodec;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * Durable watch-only audit ledger. Never writes the payments, transactions,
 * receiving_addresses, outbox_events or WooCommerce tables.
 */
final class SqliteWatchStore {
    public function __construct(private readonly PDO $pdo) {}

    /** @return array<int,array> */
    public function assignedMainnetTargets(): array {
        // Limit is intentionally strict: adding a 1001st address must not
        // silently starve its updates in a forever-first-N polling loop.
        $rows=$this->pdo->query(
            "SELECT a.address,a.assigned_at,p.created_at,p.payment_id
             FROM receiving_addresses a JOIN payments p ON p.payment_id=a.assigned_payment_id
             WHERE a.chain_code='TRON' AND a.asset_code='USDT'
               AND a.network_code='mainnet' AND a.status='assigned'
             ORDER BY a.assigned_at ASC,a.address_id ASC LIMIT 1001"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows)>1000) {
            throw new \RuntimeException('Watch-only target count exceeds audited 1000-address limit.');
        }
        return $rows;
    }

    public function load(string $scope): ?array {
        $q=$this->pdo->prepare('SELECT * FROM watch_scan_state WHERE scope_id=:scope LIMIT 1');
        $q->execute(array(':scope'=>$scope));
        $row=$q->fetch(PDO::FETCH_ASSOC);
        return is_array($row)?$row:null;
    }

    /**
     * Provider response must already have been retrieved OUTSIDE any SQLite
     * transaction. This writes the page observations and cursor in one commit.
     * If a competing worker advanced the cursor, rollback instead of skipping
     * any provider history.
     *
     * @param array<string,string> $identity
     * @param array<int,array> $decisions
     * @return array{new:int,duplicates:int,ambiguous:int}
     */
    public function commitPage(
        string $scope,
        array $identity,
        ?array $previous,
        IncomingTransferScan $query,
        IncomingTransferPage $page,
        array $decisions,
        DateTimeImmutable $now
    ): array {
        if (count($page->candidates)!==count($decisions)) {
            throw new \InvalidArgumentException('Every transfer candidate requires an audit decision.');
        }
        if ($this->pdo->inTransaction()) {
            throw new \RuntimeException('Watch writes require a top-level transaction.');
        }
        $iso=$now->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
        if (!$this->pdo->beginTransaction()) {
            throw new \RuntimeException('Could not begin watch page transaction.');
        }
        try {
            // Reserve SQLite's writer before reading while keeping PDO's
            // transaction state reliable on PHP 8.1 through 8.4.
            $this->pdo->exec('UPDATE watch_scan_state SET updated_at=updated_at WHERE 1=0');
            $current=$this->load($scope);
            $a=$current===null?null:array(
                (int)$current['window_start_ms'],(int)$current['window_end_ms'],
                $current['next_cursor'], $current['completed_until_ms']===null?null:(int)$current['completed_until_ms']
            );
            $b=$previous===null?null:array(
                (int)$previous['window_start_ms'],(int)$previous['window_end_ms'],
                $previous['next_cursor'], $previous['completed_until_ms']===null?null:(int)$previous['completed_until_ms']
            );
            if ($a!==$b) {
                throw new \RuntimeException('Watch cursor changed concurrently; retry with refreshed checkpoint.');
            }
            if ($previous!==null) {
                foreach (array('chain_code','token_code','network_code','receiver_hex','contract_hex','provider_base') as $field) {
                    if (!hash_equals((string)$previous[$field], (string)$identity[$field])) {
                        throw new \RuntimeException('Watch scope identity changed; refusing checkpoint reuse.');
                    }
                }
            }

            if ($current===null) {
                $insert=$this->pdo->prepare(
                    'INSERT INTO watch_scan_state(scope_id,chain_code,token_code,network_code,receiver_hex,
                      contract_hex,provider_base,window_start_ms,window_end_ms,next_cursor,completed_until_ms,updated_at)
                     VALUES(:s,:c,:a,:n,:r,:tc,:p,:ws,:we,:cursor,:done,:updated)'
                );
                $insert->execute(array(
                    ':s'=>$scope, ':c'=>$identity['chain_code'], ':a'=>$identity['token_code'],
                    ':n'=>$identity['network_code'], ':r'=>$identity['receiver_hex'],
                    ':tc'=>$identity['contract_hex'], ':p'=>$identity['provider_base'],
                    ':ws'=>$query->sinceMilliseconds,':we'=>$query->untilMilliseconds,
                    ':cursor'=>$page->nextCursor,
                    ':done'=>$page->nextCursor===null?$query->untilMilliseconds:null,
                    ':updated'=>$iso,
                ));
            }

            $added=0;$duplicates=0;$ambiguous=0;
            $insert=$this->pdo->prepare(
                'INSERT OR IGNORE INTO watch_observations(event_id,scope_id,chain_code,token_code,transaction_hash,
                 sender_hex,receiver_hex,contract_hex,amount_raw,block_timestamp_ms,correlation_status,
                 correlation_reason,matched_payment_id,first_seen_at)
                 VALUES(:id,:s,:c,:a,:tx,:from,:to,:contract,:amount,:ms,:status,:reason,:payment,:seen)'
            );
            $collisions=$this->pdo->prepare(
                'SELECT event_id FROM watch_observations WHERE chain_code=:c AND transaction_hash=:tx AND event_id<>:id LIMIT 1'
            );
            $mark=$this->pdo->prepare(
                "UPDATE watch_observations SET correlation_status='manual_review',
                  correlation_reason='multiple_distinct_transfer_events_same_hash',
                  matched_payment_id=NULL WHERE chain_code=:c AND transaction_hash=:tx"
            );

            foreach($page->candidates as $i=>$candidate) {
                if (!$candidate instanceof IncomingTransferCandidate || !is_array($decisions[$i])) {
                    throw new \InvalidArgumentException('Invalid transfer candidate/decision.');
                }
                if ($candidate->chainCode!==$identity['chain_code'] || $candidate->tokenCode!==$identity['token_code']
                    || AddressCodec::normalizeToHex($candidate->toAddress)!==$identity['receiver_hex']
                    || AddressCodec::normalizeToHex($candidate->tokenContractHex)!==$identity['contract_hex']) {
                    throw new \RuntimeException('Provider candidate escaped configured watch scope.');
                }
                $eventId=hash('sha256',implode('|',array(
                    $candidate->chainCode,strtolower($candidate->transactionHash),
                    AddressCodec::normalizeToHex($candidate->fromAddress),
                    AddressCodec::normalizeToHex($candidate->toAddress),
                    AddressCodec::normalizeToHex($candidate->tokenContractHex),
                    $candidate->amountRaw,(string)$candidate->blockTimestampMilliseconds
                )));
                $decision=$decisions[$i];
                $status=(string)($decision['status']??'manual_review');
                $reason=(string)($decision['reason']??'unknown');
                $paymentId=isset($decision['payment_id'])?$decision['payment_id']:null;
                if (!in_array($status,array('matched_pending_verification','manual_review','already_claimed'),true)
                    || $reason==='' || strlen($reason)>160
                    || ($status!=='matched_pending_verification'&&$paymentId!==null)
                    || ($paymentId!==null&&(!is_string($paymentId)||strlen($paymentId)>200))) {
                    throw new \RuntimeException('Unsafe watch-only correlation decision.');
                }
                $insert->execute(array(
                    ':id'=>$eventId,':s'=>$scope,':c'=>$candidate->chainCode,
                    ':a'=>$candidate->tokenCode,':tx'=>strtolower($candidate->transactionHash),
                    ':from'=>AddressCodec::normalizeToHex($candidate->fromAddress),
                    ':to'=>AddressCodec::normalizeToHex($candidate->toAddress),
                    ':contract'=>AddressCodec::normalizeToHex($candidate->tokenContractHex),
                    ':amount'=>$candidate->amountRaw,':ms'=>$candidate->blockTimestampMilliseconds,
                    ':status'=>$status,':reason'=>$reason,':payment'=>$paymentId,':seen'=>$iso,
                ));
                if ($insert->rowCount()===1)$added++;else $duplicates++;
                $collisions->execute(array(':c'=>$candidate->chainCode,':tx'=>strtolower($candidate->transactionHash),':id'=>$eventId));
                if ($collisions->fetchColumn()!==false) {
                    $mark->execute(array(':c'=>$candidate->chainCode,':tx'=>strtolower($candidate->transactionHash)));
                    // A later discovery may invalidate an older independent
                    // review. Never leave a stale positive review visible
                    // after two distinct events share one transaction hash.
                    $downgrade=$this->pdo->prepare(
                        "UPDATE watch_receipt_reviews
                         SET status='manual_review',
                             reason='transaction_contains_multiple_observations',
                             inspected_payment_id=NULL,next_attempt_at=NULL,verified_block_time=NULL
                         WHERE event_id IN (
                           SELECT event_id FROM watch_observations
                           WHERE chain_code=:c AND transaction_hash=:tx
                         )"
                    );
                    $downgrade->execute(array(':c'=>$candidate->chainCode,':tx'=>strtolower($candidate->transactionHash)));
                    // The final-state review is revocable too: a later page
                    // can expose an ambiguity in the original history index.
                    $revokeSolidified=$this->pdo->prepare(
                        "UPDATE watch_solidified_reviews
                         SET status='manual_review',
                             reason='transaction_contains_multiple_observations',
                             inspected_payment_id=NULL,next_attempt_at=NULL,
                             solidified_block_number=NULL,solidified_block_time=NULL
                         WHERE event_id IN (
                           SELECT event_id FROM watch_observations
                           WHERE chain_code=:c AND transaction_hash=:tx
                         )"
                    );
                    $revokeSolidified->execute(array(':c'=>$candidate->chainCode,':tx'=>strtolower($candidate->transactionHash)));
                    $ambiguous++;
                }
            }

            if ($current!==null) {
                $update=$this->pdo->prepare(
                    'UPDATE watch_scan_state SET window_start_ms=:ws,window_end_ms=:we,
                     next_cursor=:cursor,completed_until_ms=:done,updated_at=:updated WHERE scope_id=:scope'
                );
                $update->execute(array(
                    ':ws'=>$query->sinceMilliseconds, ':we'=>$query->untilMilliseconds,
                    ':cursor'=>$page->nextCursor,
                    ':done'=>$page->nextCursor===null?$query->untilMilliseconds:
                        ($previous['completed_until_ms']===null?null:(int)$previous['completed_until_ms']),
                    ':updated'=>$iso,':scope'=>$scope,
                ));
            }
            $this->pdo->commit();
            return array('new'=>$added,'duplicates'=>$duplicates,'ambiguous'=>$ambiguous);
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction())$this->pdo->rollBack();
            throw $e;
        }
    }
}
