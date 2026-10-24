<?php
namespace CryptoPaymentCore\Application;

use CryptoPaymentCore\Chain\IncomingTransferCandidate;
use CryptoPaymentCore\Contracts\AssetRegistry;
use CryptoPaymentCore\Contracts\AutomaticSettlementEvidenceStore;
use CryptoPaymentCore\Contracts\ExclusiveAddressCorrelator;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Contracts\TransactionRepository;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentCore\Tron\AddressCodec;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Internal, read-only, locked preflight for FUTURE automated settlement.
 *
 * This method NEVER calls PaymentApplicationService::submit(), claim(), save(),
 * or publishes a webhook. A returned "preflight_passed_not_authorized" is NOT
 * a transferable certificate and may not be used to mark an invoice paid:
 * a later state-changing API must REPEAT this gate INSIDE its own settlement
 * lock, together with independent on-chain proof and atomic ledger claiming.
 */
final class AutomaticSettlementPreflight {
    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly TransactionRepository $transactions,
        private readonly LockManager $locks,
        private readonly AssetRegistry $assets,
        private readonly AutomaticSettlementEvidenceStore $evidence,
        private readonly ExclusiveAddressCorrelator $addresses
    ) {}

    /** @return array{status:string,reason:string,payment_id:?string,transaction_hash:?string} */
    public function assess(string $eventId, string $paymentId, string $txHash): array {
        if (!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $eventId)
            || !preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $paymentId)
            || !preg_match('/^[a-fA-F0-9]{64}$/D', $txHash)) {
            return self::blocked('invalid_gate_input');
        }
        // This scope matches PaymentApplicationService's settlement lock.
        // In the SQLite runtime this is a cross-process flock + DB transaction.
        return $this->locks->synchronized('payment:'.$paymentId,
            fn():array=>$this->assessInsideSettlementLock($eventId,$paymentId,$txHash));
    }

    /**
     * Internal gate for an ALREADY-held atomic payment lock. Calling without
     * a transaction is refused by the trusted SQLite evidence adapter.
     * The result is NOT a transferable settlement authorization.
     * Re-run this method within the FINAL state-changing transaction.
     *
     * @return array{status:string,reason:string,payment_id:?string,transaction_hash:?string}
     */
    public function assessInsideSettlementLock(string $eventId,string $paymentId,string $txHash):array {
            if (!preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $eventId)
                || !preg_match('/^[a-zA-Z0-9_-]{1,200}$/D', $paymentId)
                || !preg_match('/^[a-fA-F0-9]{64}$/D', $txHash)) {
                return self::blocked('invalid_gate_input');
            }
            $block=static fn(string $reason):array=>self::blocked($reason);
            $payment=$this->payments->findById($paymentId);
            if ($payment===null)return $block('payment_not_found');
            $invoice=$payment->invoice();

            // Narrow first implementation: configured TRON MAINNET USDT only.
            // No wallet-shared Woo integration, testnet settlement or
            // cross-merchant matching can use this preflight.
            if ($invoice->chainCode()!=='TRON'||$invoice->tokenCode()!=='USDT'
                ||$invoice->expectedAmount()->decimals()!==6) {
                return $block('asset_or_network_not_supported');
            }
            $asset=$this->assets->find('TRON','USDT');
            if($asset===null||$asset->networkCode()!=='mainnet'
                ||$asset->decimals()!==6 ||$asset->contractIdentifier()===null) {
                return $block('asset_configuration_unavailable');
            }
            if($invoice->assetFingerprint()===null
                ||!hash_equals($asset->fingerprint(),$invoice->assetFingerprint())) {
                return $block('immutable_asset_identity_mismatch');
            }
            if(!in_array($invoice->status(),array(
                InvoiceStatus::WAITING_PAYMENT,InvoiceStatus::EXPIRED
            ),true) ||$invoice->isPaid() ||$invoice->paidAmount()!==null
                ||$invoice->allowPartial() ||$invoice->acceptLatePayment()
                ||$invoice->gracePeriodSeconds()!==0) {
                return $block('invoice_not_eligible_for_automatic_settlement');
            }
            if($invoice->expiresAt()===null) {
                return $block('invoice_deadline_missing');
            }
            $hash=strtolower($txHash);
            if($this->transactions->findByChainAndHash('TRON',$hash)!==null) {
                return $block('transaction_already_claimed');
            }
            $record=$this->evidence->findByEventId($eventId);
            if($record===null) return $block('complete_receipt_evidence_missing');
            $expected=array(
                'event_id'=>$eventId,
                'chain_code'=>'TRON','token_code'=>'USDT',
                'matched_payment_id'=>$paymentId,
                'receipt_payment_id'=>$paymentId,
                'solidified_payment_id'=>$paymentId,
                'correlation_status'=>'matched_pending_verification',
                'receipt_status'=>'verified_review_only',
                'solidified_status'=>'solidified_review_only'
            );
            foreach($expected as $field=>$value) {
                if(!isset($record[$field])||!is_string($record[$field])
                    ||!hash_equals($value,$record[$field])) {
                    return $block('receipt_audit_identity_or_state_changed');
                }
            }
            if(!isset($record['transaction_hash'])||!is_string($record['transaction_hash'])
                ||!hash_equals($hash,strtolower($record['transaction_hash']))) {
                return $block('transaction_hash_mismatch');
            }
            $receiver=AddressCodec::normalizeToHex((string)($record['receiver_hex']??''));
            $sender=AddressCodec::normalizeToHex((string)($record['sender_hex']??''));
            $contract=AddressCodec::normalizeToHex((string)($record['contract_hex']??''));
            $invoiceReceiver=$this->assets->normalizeReceiver($asset,$invoice->receiverAddress());
            $configuredContract=AddressCodec::normalizeToHex($asset->contractIdentifier());
            if($receiver===''||$sender===''||$contract===''||$invoiceReceiver===''
                ||$configuredContract===''
                ||!hash_equals($receiver,$invoiceReceiver)
                ||!hash_equals($contract,$configuredContract)) {
                return $block('chain_contract_or_receiver_changed');
            }
            $amount=(string)($record['amount_raw']??'');
            if(!preg_match('/^[0-9]+$/D',$amount)||preg_match('/^0+$/D',$amount)) {
                return $block('invalid_observed_amount');
            }
            $ms=$record['block_timestamp_ms']??null;
            $height=$record['solidified_block_number']??null;
            if(!is_int($ms)&&!(is_string($ms)&&ctype_digit($ms))) {
                return $block('missing_chain_block_time');
            }
            if(!is_int($height)&&!(is_string($height)&&ctype_digit($height))) {
                return $block('missing_solidified_block_height');
            }
            if((int)$ms<=0||(int)$height<=0) {
                return $block('invalid_solidified_block_metadata');
            }
            // Other timestamp fields from both independently verified audit
            // stages must agree with the exact on-chain block second.
            try {
                $second=intdiv((int)$ms,1000);
                $chainTime=(new DateTimeImmutable('@'.$second))->setTimezone(new DateTimeZone('UTC'));
                $verifiedTime=new DateTimeImmutable((string)($record['verified_block_time']??''), new DateTimeZone('UTC'));
                $solidifiedTime=new DateTimeImmutable((string)($record['solidified_block_time']??''), new DateTimeZone('UTC'));
            } catch(\Throwable $e) {
                return $block('receipt_timestamp_invalid');
            }
            if($verifiedTime->getTimestamp()!==$second
                ||$solidifiedTime->getTimestamp()!==$second) {
                return $block('independent_block_timestamps_disagree');
            }
            // Invoice date limits are evaluated using BLOCK TIME, never
            // the observer server clock or time of late processing.
            if($chainTime<$invoice->createdAt()
                ||$chainTime>$invoice->effectiveExpiresAt()) {
                return $block('transaction_outside_invoice_window');
            }
            $candidate=new IncomingTransferCandidate(
                'TRON','USDT',$hash,$sender,$receiver,$contract,$amount,(int)$ms
            );
            $correlation=$this->addresses->correlate($candidate);
            if(($correlation['status']??null)!=='matched_pending_verification'
                ||($correlation['payment_id']??null)!==$paymentId
                ||($correlation['invoice_id']??null)!==$invoice->id()) {
                return $block('exclusive_invoice_assignment_no_longer_valid');
            }

            try {
                $synthetic=new Transaction(
                    $paymentId,$invoice->id(),'TRON',$hash,
                    new TokenAmount('USDT',$amount,6),
                    $sender,$receiver,(int)$height,$chainTime,
                    array('preflight_only'=>true),
                    $chainTime
                );
                // Uses exactly the PR #12 invoice invariants, but no mutation.
                $invoice->assertConfirmable($synthetic);
            } catch(\Throwable $e) {
                return $block('invoice_domain_confirmation_rejected');
            }
            return array(
                'status'=>'preflight_passed_not_authorized',
                'reason'=>'current_locked_invoice_and_complete_receipt_audit_consistent',
                'payment_id'=>$paymentId,
                'transaction_hash'=>$hash
            );
    }

    private static function blocked(string $reason):array {
        return array(
            'status'=>'manual_review','reason'=>$reason,
            'payment_id'=>null,'transaction_hash'=>null
        );
    }
}
