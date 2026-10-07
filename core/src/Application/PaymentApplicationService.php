<?php
namespace CryptoPaymentCore\Application;

use DateTimeImmutable;
use CryptoPaymentCore\Application\Command\CreatePayment;
use CryptoPaymentCore\Application\Command\SubmitTransaction;
use CryptoPaymentCore\Application\Result\PaymentOperationResult;
use CryptoPaymentCore\Chain\VerificationRequest;
use CryptoPaymentCore\Contracts\AssetRegistry;
use CryptoPaymentCore\Contracts\Clock;
use CryptoPaymentCore\Contracts\EventPublisher;
use CryptoPaymentCore\Contracts\LockManager;
use CryptoPaymentCore\Contracts\PaymentRepository;
use CryptoPaymentCore\Contracts\TransactionRepository;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Domain\Event\DomainEvent;
use CryptoPaymentCore\Domain\Exception\PaymentStateException;
use CryptoPaymentCore\Domain\Exception\TransactionConflict;
use CryptoPaymentCore\Domain\Invoice\Invoice;
use CryptoPaymentCore\Domain\Invoice\InvoiceStatus;
use CryptoPaymentCore\Domain\Payment\Payment;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentCore\Payment\VerificationDisposition;
use CryptoPaymentCore\Payment\VerificationPolicy;

final class PaymentApplicationService {
    public function __construct(
        private readonly PaymentRepository $payments,
        private readonly TransactionRepository $transactions,
        private readonly LockManager $locks,
        private readonly Clock $clock,
        private readonly EventPublisher $events,
        private readonly VerifierRegistry $verifiers,
        private readonly ?AssetRegistry $assets = null
    ) {}

    public function create(CreatePayment $command): PaymentOperationResult {
        $scope = 'external:' . $command->externalReference;

        return $this->locks->synchronized($scope, function () use ($command): PaymentOperationResult {
            $existing = $this->payments->findByExternalReference($command->externalReference);
            if ($existing !== null) {
                if (!$this->existingPaymentMatchesCreateCommand($existing, $command)) {
                    throw new PaymentStateException(
                        'external_reference_conflict',
                        'External reference already belongs to a payment with different payment semantics.'
                    );
                }
                return new PaymentOperationResult(true, 'payment_reused', false, $existing);
            }

            $chainCode = strtoupper($command->chainCode);
            $tokenCode = strtoupper($command->tokenCode);
            $receiverAddress = $command->receiverAddress;
            $assetFingerprint = null;
            if ($this->assets !== null) {
                $asset = $this->assets->find($chainCode, $tokenCode);
                if ($asset === null) {
                    throw new \InvalidArgumentException('Unsupported payment asset: ' . $chainCode . '/' . $tokenCode);
                }
                if ($asset->decimals() !== $command->tokenDecimals) {
                    throw new \InvalidArgumentException('Token decimals do not match the configured asset definition.');
                }
                $receiverAddress = $this->assets->normalizeReceiver($asset, $command->receiverAddress);
                if ($receiverAddress === '') {
                    throw new \InvalidArgumentException('Receiver address is invalid for the selected chain.');
                }
                $assetFingerprint = $asset->fingerprint();
            }

            if ($command->expiresInSeconds !== null && ($command->expiresInSeconds < 1 || $command->expiresInSeconds > 2592000)) {
                throw new \InvalidArgumentException('expiresInSeconds must be between 1 second and 30 days.');
            }
            if ($command->gracePeriodSeconds < 0 || $command->gracePeriodSeconds > 604800) {
                throw new \InvalidArgumentException('gracePeriodSeconds must be between 0 seconds and 7 days.');
            }
            if ($command->minPartialAmountRaw !== null) {
                if (!$command->allowPartial) {
                    throw new \InvalidArgumentException('minPartialAmountRaw requires partial payments.');
                }
                if (!preg_match('/^[0-9]+$/', $command->minPartialAmountRaw)
                    || preg_match('/^0+$/', $command->minPartialAmountRaw)
                    || \CryptoPaymentCore\Support\DecimalInteger::compare($command->minPartialAmountRaw, $command->expectedAmountRaw) > 0) {
                    throw new \InvalidArgumentException('minPartialAmountRaw must be a positive raw amount not exceeding the invoice amount.');
                }
            }
            $createdAt = $this->clock->now();
            $expiresAt = $command->expiresInSeconds !== null
                ? $createdAt->modify('+' . $command->expiresInSeconds . ' seconds')
                : null;

            $amount = new TokenAmount(
                $tokenCode,
                $command->expectedAmountRaw,
                $command->tokenDecimals
            );
            $invoice = new Invoice(
                $command->invoiceId,
                $chainCode,
                $amount,
                $receiverAddress,
                strtoupper($command->fiatCurrency),
                $command->fiatAmount,
                $createdAt,
                InvoiceStatus::WAITING_PAYMENT,
                null,
                null,
                null,
                null,
                null,
                $assetFingerprint,
                $command->allowPartial,
                $expiresAt,
                $command->acceptLatePayment,
                $command->trackOverpayment,
                $command->minPartialAmountRaw,
                $command->gracePeriodSeconds,
                $command->quoteId
            );
            $payment = new Payment($command->paymentId, $command->externalReference, $invoice);
            $this->payments->save($payment);
            $this->events->publish(new DomainEvent('payment.created', array(
                'payment_id' => $payment->id(),
                'invoice_id' => $invoice->id(),
                'external_reference' => $payment->externalReference(),
                'chain_code' => $invoice->chainCode(),
                'asset_code' => $invoice->tokenCode(),
                'token_code' => $invoice->tokenCode(),
                'expected_amount_raw' => $invoice->expectedAmount()->raw(),
                'allow_partial' => $invoice->allowPartial(),
                'min_partial_amount_raw' => $invoice->minPartialAmountRaw(),
                'expires_at' => $invoice->expiresAt()?->format(DATE_ATOM),
                'effective_expires_at' => $invoice->effectiveExpiresAt()?->format(DATE_ATOM),
                'quote_id' => $invoice->quoteId(),
            ), $this->clock->now()));

            return new PaymentOperationResult(true, 'payment_created', false, $payment);
        });
    }

    public function submit(SubmitTransaction $command): PaymentOperationResult {
        $paymentIdentity = $this->requirePayment($command->paymentId);
        $invoiceIdentity = $paymentIdentity->invoice();
        $txHash = trim($command->transactionHash);

        if ($this->assets !== null) {
            $asset = $this->assets->find($invoiceIdentity->chainCode(), $invoiceIdentity->tokenCode());
            if ($asset === null) {
                return new PaymentOperationResult(false, 'asset_configuration_unavailable', false, $paymentIdentity);
            }
            $txHash = $this->assets->normalizeTransactionReference($asset, $txHash);
        }

        if ($txHash === '') {
            return new PaymentOperationResult(false, 'invalid_transaction_reference', true, $paymentIdentity);
        }

        $preflight = $this->locks->synchronized('payment:' . $command->paymentId, function () use ($command, $txHash): PaymentOperationResult|array {
            $payment = $this->requirePayment($command->paymentId);
            $invoice = $payment->invoice();

            if ($invoice->isPaid()) {
                if ($invoice->transactionHash() !== null && hash_equals($invoice->transactionHash(), $txHash)) {
                    return new PaymentOperationResult(true, 'payment_already_confirmed', false, $payment);
                }
                $applied = $this->transactions->findByChainAndHash($invoice->chainCode(), $txHash);
                if ($applied !== null && $applied->paymentId() === $payment->id()) {
                    return new PaymentOperationResult(true, 'transaction_already_applied', false, $payment);
                }
                return new PaymentOperationResult(false, 'manual_review', false, $payment);
            }
            if ($invoice->status() === InvoiceStatus::MANUAL_REVIEW) {
                return new PaymentOperationResult(false, 'manual_review', false, $payment);
            }
            if ($invoice->status() === InvoiceStatus::LATE_PAYMENT) {
                return new PaymentOperationResult(false, 'late_payment', false, $payment);
            }
            if ($invoice->status() === InvoiceStatus::CANCELLED) {
                return new PaymentOperationResult(false, 'payment_cancelled', false, $payment);
            }

            if ($invoice->expireIfDue($this->clock->now())) {
                $this->payments->save($payment);
                $this->events->publish(new DomainEvent('payment.expired', array(
                    'payment_id'=>$payment->id(),
                    'invoice_id'=>$invoice->id(),
                    'paid_amount_raw'=>$invoice->paidAmount()?->raw(),
                ), $this->clock->now()));
            }

            if ($this->assets !== null && $invoice->assetFingerprint() !== null) {
                $currentAsset = $this->assets->find($invoice->chainCode(), $invoice->tokenCode());
                if ($currentAsset === null || !hash_equals($invoice->assetFingerprint(), $currentAsset->fingerprint())) {
                    $invoice->markManualReview('asset_configuration_changed');
                    $this->payments->save($payment);
                    $this->events->publish(new DomainEvent('payment.manual_review', array(
                        'payment_id' => $payment->id(),
                        'code' => 'asset_configuration_changed',
                        'transaction_hash' => $txHash,
                    ), $this->clock->now()));
                    return new PaymentOperationResult(false, 'manual_review', false, $payment);
                }
            }

            $existing = $this->transactions->findByChainAndHash($invoice->chainCode(), $txHash);
            if ($existing !== null && $existing->paymentId() === $payment->id()) {
                return new PaymentOperationResult(true, 'transaction_already_applied', false, $payment);
            }
            if ($existing !== null && $existing->paymentId() !== $payment->id()) {
                $invoice->markVerificationFailed('duplicate_tx');
                $this->payments->save($payment);
                $this->events->publish(new DomainEvent('payment.verification_failed', array(
                    'payment_id' => $payment->id(),
                    'code' => 'duplicate_tx',
                    'transaction_hash' => $txHash,
                ), $this->clock->now()));
                return new PaymentOperationResult(false, 'duplicate_tx', true, $payment);
            }

            return array('payment' => $payment, 'invoice' => $invoice);
        });

        if ($preflight instanceof PaymentOperationResult) {
            return $preflight;
        }

        /** @var Payment $payment */
        $payment = $preflight['payment'];
        $invoice = $payment->invoice();
        $verifier = $this->verifiers->forAsset($invoice->chainCode(), $invoice->tokenCode());
        $verification = $verifier->verify(new VerificationRequest(
            $txHash,
            $invoice->receiverAddress(),
            $invoice->minimumNextTransactionRaw(),
            $invoice->createdAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
        ));

        $disposition = VerificationPolicy::classify($verification);
        $payload = $verification->toArray();

        return $this->locks->synchronized('payment:' . $command->paymentId, function () use ($command, $txHash, $disposition, $verification, $payload): PaymentOperationResult {
            $payment = $this->requirePayment($command->paymentId);
            $invoice = $payment->invoice();

            if ($invoice->isPaid()) {
                if ($invoice->transactionHash() !== null && hash_equals($invoice->transactionHash(), $txHash)) {
                    return new PaymentOperationResult(true, 'payment_already_confirmed', false, $payment, $payload);
                }
                $applied = $this->transactions->findByChainAndHash($invoice->chainCode(), $txHash);
                if ($applied !== null && $applied->paymentId() === $payment->id()) {
                    return new PaymentOperationResult(true, 'transaction_already_applied', false, $payment, $payload);
                }
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
            }
            if ($invoice->status() === InvoiceStatus::MANUAL_REVIEW) {
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
            }
            if ($invoice->status() === InvoiceStatus::LATE_PAYMENT) {
                return new PaymentOperationResult(false, 'late_payment', false, $payment, $payload);
            }
            if ($invoice->status() === InvoiceStatus::CANCELLED) {
                return new PaymentOperationResult(false, 'payment_cancelled', false, $payment, $payload);
            }

            if ($disposition === VerificationDisposition::RETRYABLE) {
                return new PaymentOperationResult(
                    false,
                    (string) ($verification->code() ?? 'verification_retryable'),
                    true,
                    $payment,
                    $payload
                );
            }

            if ($disposition === VerificationDisposition::REJECTED) {
                $code = (string) ($verification->code() ?? 'verification_failed');
                $invoice->markVerificationFailed($code);
                $this->payments->save($payment);
                $this->events->publish(new DomainEvent('payment.verification_failed', array(
                    'payment_id' => $payment->id(),
                    'code' => $code,
                    'transaction_hash' => $txHash,
                ), $this->clock->now()));
                return new PaymentOperationResult(false, $code, true, $payment, $payload);
            }

            if ($disposition === VerificationDisposition::MANUAL_REVIEW) {
                $code = (string) ($verification->code() ?? 'manual_review');
                $invoice->markManualReview($code);
                $this->payments->save($payment);
                $this->events->publish(new DomainEvent('payment.manual_review', array(
                    'payment_id' => $payment->id(),
                    'code' => $code,
                    'transaction_hash' => $txHash,
                ), $this->clock->now()));
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
            }

            $existing = $this->transactions->findByChainAndHash($invoice->chainCode(), $txHash);
            if ($existing !== null && $existing->paymentId() === $payment->id()) {
                return new PaymentOperationResult(true, 'transaction_already_applied', false, $payment, $payload);
            }
            if ($existing !== null && $existing->paymentId() !== $payment->id()) {
                $invoice->markVerificationFailed('duplicate_tx');
                $this->payments->save($payment);
                return new PaymentOperationResult(false, 'duplicate_tx', true, $payment, $payload);
            }

            $outcome = 'payment_confirmed';
            try {
                $transaction = $this->transactionFromVerification($payment, $txHash, $payload);
                $invoice->assertConfirmable($transaction);
                $this->transactions->claim($transaction);
                $outcome = $invoice->recordConfirmedTransaction($transaction, $this->clock->now());
            } catch (TransactionConflict $e) {
                $invoice->markVerificationFailed('duplicate_tx');
                $this->payments->save($payment);
                return new PaymentOperationResult(false, 'duplicate_tx', true, $payment, $payload);
            } catch (PaymentStateException $e) {
                if ($e->errorCode === 'settlement_partial_below_minimum') {
                    $invoice->markVerificationFailed('partial_below_minimum');
                    $this->payments->save($payment);
                    return new PaymentOperationResult(false, 'partial_below_minimum', true, $payment, $payload);
                }
                $invoice->markManualReview($e->errorCode);
                $this->payments->save($payment);
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
            }

            $this->payments->save($payment);

            $eventName = match ($outcome) {
                'payment_partially_paid' => 'payment.partial_received',
                'payment_overpaid' => 'payment.overpaid',
                'late_payment' => 'payment.late_received',
                default => 'payment.confirmed',
            };
            $this->events->publish(new DomainEvent($eventName, array(
                'payment_id' => $payment->id(),
                'invoice_id' => $invoice->id(),
                'transaction_hash' => $txHash,
                'transaction_amount_raw' => (string) ($payload['amount_raw'] ?? ''),
                'paid_amount_raw' => $invoice->paidAmount()?->raw(),
                'remaining_amount_raw' => $invoice->remainingAmountRaw(),
            ), $this->clock->now()));

            if ($outcome === 'late_payment') {
                return new PaymentOperationResult(false, 'late_payment', false, $payment, $payload);
            }
            return new PaymentOperationResult(true, $outcome, false, $payment, $payload);
        });
    }

    public function refresh(string $paymentId): Payment {
        return $this->locks->synchronized('payment:' . $paymentId, function () use ($paymentId): Payment {
            $payment = $this->requirePayment($paymentId);
            $invoice = $payment->invoice();
            if ($invoice->expireIfDue($this->clock->now())) {
                $this->payments->save($payment);
                $this->events->publish(new DomainEvent('payment.expired', array(
                    'payment_id'=>$payment->id(),
                    'invoice_id'=>$invoice->id(),
                    'paid_amount_raw'=>$invoice->paidAmount()?->raw(),
                ), $this->clock->now()));
            }
            return $payment;
        });
    }

    private function existingPaymentMatchesCreateCommand(Payment $payment, CreatePayment $command): bool {
        $invoice = $payment->invoice();
        $chainCode = strtoupper($command->chainCode);
        $tokenCode = strtoupper($command->tokenCode);
        $receiverAddress = $command->receiverAddress;
        $existingReceiver = $invoice->receiverAddress();

        if ($this->assets !== null) {
            $asset = $this->assets->find($chainCode, $tokenCode);
            if ($asset === null || $asset->decimals() !== $command->tokenDecimals) {
                return false;
            }
            $receiverAddress = $this->assets->normalizeReceiver($asset, $receiverAddress);
            $existingReceiver = $this->assets->normalizeReceiver($asset, $existingReceiver);
            if ($receiverAddress === '' || $existingReceiver === '') {
                return false;
            }
            if ($invoice->assetFingerprint() !== null
                && !hash_equals($invoice->assetFingerprint(), $asset->fingerprint())) {
                return false;
            }
        }

        $existingExpires = $invoice->expiresAt() === null
            ? null
            : $invoice->expiresAt()->getTimestamp() - $invoice->createdAt()->getTimestamp();

        return $payment->externalReference() === $command->externalReference
            && $invoice->chainCode() === $chainCode
            && $invoice->tokenCode() === $tokenCode
            && $invoice->expectedAmount()->decimals() === $command->tokenDecimals
            && $invoice->expectedAmount()->raw() === $command->expectedAmountRaw
            && hash_equals($existingReceiver, $receiverAddress)
            && $invoice->fiatCurrency() === strtoupper($command->fiatCurrency)
            && $invoice->fiatAmount() === $command->fiatAmount
            && $invoice->allowPartial() === $command->allowPartial
            && $existingExpires === $command->expiresInSeconds
            && $invoice->acceptLatePayment() === $command->acceptLatePayment
            && $invoice->trackOverpayment() === $command->trackOverpayment
            && $invoice->minPartialAmountRaw() === $command->minPartialAmountRaw
            && $invoice->gracePeriodSeconds() === $command->gracePeriodSeconds
            && $invoice->quoteId() === $command->quoteId;
    }

    private function requirePayment(string $paymentId): Payment {
        $payment = $this->payments->findById($paymentId);
        if ($payment === null) {
            throw new \RuntimeException('Payment not found: ' . $paymentId);
        }
        return $payment;
    }

    private function transactionFromVerification(Payment $payment, string $txHash, array $verification): Transaction {
        $invoice = $payment->invoice();
        $amountRaw = (string) ($verification['amount_raw'] ?? '');
        if (!preg_match('/^[0-9]+$/', $amountRaw)) {
            throw new PaymentStateException('verified_amount_invalid', 'Confirmed verification did not contain a strict unsigned integer amount.');
        }

        $blockTime = $this->parseBlockTime($verification['block_timestamp'] ?? null);

        return new Transaction(
            $payment->id(),
            $invoice->id(),
            $invoice->chainCode(),
            $txHash,
            new TokenAmount($invoice->tokenCode(), $amountRaw, $invoice->expectedAmount()->decimals()),
            (string) ($verification['from_address'] ?? ''),
            (string) ($verification['to_address'] ?? $invoice->receiverAddress()),
            isset($verification['block_number']) && $verification['block_number'] !== null ? (int) $verification['block_number'] : null,
            $blockTime,
            isset($verification['raw_response']) && is_array($verification['raw_response']) ? $verification['raw_response'] : array(),
            $this->clock->now()
        );
    }
    private function parseBlockTime(mixed $value): ?DateTimeImmutable {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_int($value) || (is_string($value) && preg_match('/^[0-9]+$/', $value))) {
            $timestamp = (int) $value;
            if ($timestamp > 9999999999) {
                $timestamp = intdiv($timestamp, 1000);
            }
            return $timestamp > 0
                ? (new DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'))
                : null;
        }

        if (is_string($value)) {
            try {
                return (new DateTimeImmutable($value, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

}
