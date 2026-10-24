<?php
namespace CryptoPaymentCore\Application;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\AutomaticSettlementEvidenceStore;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\AtomicSettlementOutbox;
use CryptoPaymentCore\Contracts\AtomicSettlementLockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Contracts\SolidifiedReceiptInspector;
use CryptoPaymentCore\Contracts\TransactionRepository;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentCore\Tron\AddressCodec;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Isolated experimental settlement operation. DISABLED BY DEFAULT.
 *
 * Steps:
 *  1. Under payment lock read trustworthy audit and preflight it.
 *  2. Outside lock obtain a FRESH solidified full-receipt chain check.
 *  3. Under same payment lock re-evaluate the entire Core preflight and
 *     original audit data before ATOMICALLY recording tx claim, payment state,
 *     and durable payment.confirmed outbox event.
 *
 * Runtime integration MUST use SqliteImmediateSettlementLockManager and
 * repositories/outbox backed by the same PDO connection. This is NOT wired
 * to REST, WooCommerce, cron or any production payment worker. No refunds.
 */
final class AtomicAutomaticSettlementService {
    public function __construct(
        private readonly AutomaticSettlementPreflight $preflight,
        private readonly AutomaticSettlementEvidenceStore $evidence,
        private readonly SolidifiedReceiptInspector $inspector,
        private readonly PaymentRepository $payments,
        private readonly TransactionRepository $transactions,
        private readonly AtomicSettlementLockManager $locks,
        private readonly Clock $clock,
        private readonly AtomicSettlementOutbox $events,
        private readonly bool $experimentalEnabled=false
    ) {}

    /**
     * @return array{status:string,reason:string,payment_id:?string,transaction_hash:?string}
     */
    public function settle(string $eventId,string $paymentId,string $transactionHash):array {
        $reject=static fn(string $reason):array=>self::rejected($reason);
        if(!$this->experimentalEnabled)return $reject('atomic_settlement_disabled');
        if(!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$eventId)
            ||!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D',$paymentId)
            ||!preg_match('/^[a-fA-F0-9]{64}$/D',$transactionHash)) {
            return $reject('invalid_atomic_settlement_input');
        }
        $hash=strtolower($transactionHash);
        $scope='payment:'.$paymentId;

        // Stage one validates trusted local audit in the transaction.
        $candidate=$this->locks->synchronized($scope,function()use($eventId,$paymentId,$hash):?IncomingTransferCandidate {
            $gate=$this->preflight->assessInsideSettlementLock($eventId,$paymentId,$hash);
            if($gate['status']!=='preflight_passed_not_authorized')return null;
            $record=$this->evidence->findByEventId($eventId);
            return $record===null?null:self::candidate($record);
        });
        if($candidate===null)return $reject('initial_locked_preflight_rejected');

        // No remote call may occur within SQLite or the per-payment file lock.
        // The inspector independently checks BOTH solidified transaction body
        // and its full execution receipt, with exactly one Transfer event.
        try {
            $fresh=$this->inspector->inspect($candidate);
        } catch(\Throwable $e) {
            return $reject('fresh_solidified_verifier_unavailable');
        }
        if(!is_array($fresh)||($fresh['status']??null)!=='solidified_review_only'
            ||!is_int($fresh['block_number']??null)||$fresh['block_number']<=0
            ||!is_string($fresh['block_time']??null)) {
            return $reject('fresh_solidified_receipt_unavailable_or_rejected');
        }
        $utc=new DateTimeZone('UTC');
        $freshTime=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$fresh['block_time'],$utc);
        if($freshTime===false||$freshTime->format('Y-m-d H:i:s')!==$fresh['block_time']
            ||$freshTime->getTimestamp()!==intdiv($candidate->blockTimestampMilliseconds,1000)) {
            return $reject('fresh_chain_block_timestamp_mismatch');
        }

        // Stage two repeats the WHOLE locked audit/ownership proof. A caller
        // cannot reuse the stage-one result if an invoice, watch row, receipt,
        // wallet assignment or duplicate claim changed while the API ran.
        return $this->locks->synchronized($scope,function()use(
            $eventId,$paymentId,$hash,$candidate,$fresh,$freshTime,$reject
        ):array {
            $gate=$this->preflight->assessInsideSettlementLock($eventId,$paymentId,$hash);
            if($gate['status']!=='preflight_passed_not_authorized') {
                return $reject('final_locked_preflight_rejected');
            }
            $record=$this->evidence->findByEventId($eventId);
            if($record===null)return $reject('final_chain_evidence_missing');
            $current=self::candidate($record);
            if(!self::sameCandidate($candidate,$current)
                ||(int)$record['solidified_block_number']!==$fresh['block_number']) {
                return $reject('evidence_changed_while_verifying');
            }
            $payment=$this->payments->findById($paymentId);
            $invoice=$payment?->invoice();
            if($invoice===null)return $reject('invoice_disappeared_during_settlement');
            if(!in_array($invoice->status(),array(InvoiceStatus::WAITING_PAYMENT,InvoiceStatus::EXPIRED),true)
                ||$invoice->isPaid()) {
                return $reject('invoice_no_longer_unpaid');
            }

            $now=$this->clock->now();
            // No user-provided verification output can reach this Transaction:
            // every field is reconstructed from the locked SQLite evidence.
            $transaction=new Transaction(
                $paymentId,$invoice->id(),'TRON',$hash,
                new TokenAmount('USDT',$current->amountRaw,6),
                $current->fromAddress,$current->toAddress,
                $fresh['block_number'],$freshTime,
                array('source'=>'full_solidified_receipt','event_id'=>$eventId),
                $now
            );
            $invoice->assertConfirmable($transaction);
            $outcome=$invoice->recordConfirmedTransaction($transaction,$now);
            // No late receipt, partial payment or manual policy may enter the
            // automatic path. Any unexpected new state aborts the WHOLE
            // database transaction, rather than preserving a tx claim.
            if(!in_array($outcome,array('payment_confirmed','payment_overpaid'),true)) {
                throw new \RuntimeException('Unexpected non-payable automatic settlement outcome.');
            }
            $this->transactions->claim($transaction);
            $this->payments->save($payment);
            $this->events->publish(new DomainEvent(
                $outcome==='payment_overpaid'?'payment.overpaid':'payment.confirmed',
                array(
                    'payment_id'=>$paymentId,
                    'invoice_id'=>$invoice->id(),
                    'transaction_hash'=>$hash,
                    'transaction_amount_raw'=>$current->amountRaw,
                    'paid_amount_raw'=>$invoice->paidAmount()?->raw(),
                    'remaining_amount_raw'=>$invoice->remainingAmountRaw(),
                    'origin'=>'automatic_solidified_atomic_settlement',
                    'watch_event_id'=>$eventId
                ),$now
            ));
            return array(
                'status'=>'settled',
                'reason'=>$outcome,
                'payment_id'=>$paymentId,
                'transaction_hash'=>$hash
            );
        });
    }

    private static function candidate(array $r):IncomingTransferCandidate {
        return new IncomingTransferCandidate(
            (string)$r['chain_code'],(string)$r['token_code'],
            strtolower((string)$r['transaction_hash']),
            (string)$r['sender_hex'],(string)$r['receiver_hex'],
            (string)$r['contract_hex'],(string)$r['amount_raw'],
            (int)$r['block_timestamp_ms']
        );
    }

    private static function sameCandidate(IncomingTransferCandidate $a,IncomingTransferCandidate $b):bool {
        return $a->chainCode===$b->chainCode
            &&$a->tokenCode===$b->tokenCode
            &&hash_equals($a->transactionHash,$b->transactionHash)
            &&AddressCodec::normalizeToHex($a->fromAddress)===AddressCodec::normalizeToHex($b->fromAddress)
            &&AddressCodec::normalizeToHex($a->toAddress)===AddressCodec::normalizeToHex($b->toAddress)
            &&AddressCodec::normalizeToHex($a->tokenContractHex)===AddressCodec::normalizeToHex($b->tokenContractHex)
            &&$a->amountRaw===$b->amountRaw
            &&$a->blockTimestampMilliseconds===$b->blockTimestampMilliseconds;
    }

    private static function rejected(string $reason):array {
        return array('status'=>'not_settled','reason'=>$reason,'payment_id'=>null,'transaction_hash'=>null);
    }
}
