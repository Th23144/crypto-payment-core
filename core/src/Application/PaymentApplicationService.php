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
                return new PaymentOperationResult(true, 'payment_reused', false, $existing);
            }

            $chainCode = strtoupper($command->chainCode);
            $tokenCode = strtoupper($command->tokenCode);
            $assetFingerprint = null;
            if ($this->assets !== null) {
                $asset = $this->assets->find($chainCode, $tokenCode);
                if ($asset === null) {
                    throw new \InvalidArgumentException('Unsupported payment asset: ' . $chainCode . '/' . $tokenCode);
                }
                if ($asset->decimals() !== $command->tokenDecimals) {
                    throw new \InvalidArgumentException('Token decimals do not match the configured asset definition.');
                }
                if (!$this->assets->isValidReceiver($asset, $command->receiverAddress)) {
                    throw new \InvalidArgumentException('Receiver address is invalid for the selected chain.');
                }
                $assetFingerprint = $asset->fingerprint();
            }

            $amount = new TokenAmount(
                $tokenCode,
                $command->expectedAmountRaw,
                $command->tokenDecimals
            );
            $invoice = new Invoice(
                $command->invoiceId,
                $chainCode,
                $amount,
                $command->receiverAddress,
                strtoupper($command->fiatCurrency),
                $command->fiatAmount,
                $this->clock->now(),
                InvoiceStatus::WAITING_PAYMENT,
                null,
                null,
                null,
                null,
                null,
                $assetFingerprint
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

            if ($invoice->status() === InvoiceStatus::PAID_CONFIRMED) {
                if ($invoice->transactionHash() !== null && hash_equals($invoice->transactionHash(), $txHash)) {
                    return new PaymentOperationResult(true, 'payment_already_confirmed', false, $payment);
                }
                return new PaymentOperationResult(false, 'manual_review', false, $payment);
            }
            if ($invoice->status() === InvoiceStatus::MANUAL_REVIEW) {
                return new PaymentOperationResult(false, 'manual_review', false, $payment);
            }
            if ($invoice->status() === InvoiceStatus::CANCELLED) {
                return new PaymentOperationResult(false, 'payment_cancelled', false, $payment);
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
            $invoice->expectedAmount()->raw(),
            $invoice->createdAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s')
        ));

        $disposition = VerificationPolicy::classify($verification);
        $payload = $verification->toArray();

        return $this->locks->synchronized('payment:' . $command->paymentId, function () use ($command, $txHash, $disposition, $verification, $payload): PaymentOperationResult {
            $payment = $this->requirePayment($command->paymentId);
            $invoice = $payment->invoice();

            if ($invoice->status() === InvoiceStatus::PAID_CONFIRMED) {
                if ($invoice->transactionHash() !== null && hash_equals($invoice->transactionHash(), $txHash)) {
                    return new PaymentOperationResult(true, 'payment_already_confirmed', false, $payment, $payload);
                }
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
            }
            if ($invoice->status() === InvoiceStatus::MANUAL_REVIEW) {
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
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
            if ($existing !== null && $existing->paymentId() !== $payment->id()) {
                $invoice->markVerificationFailed('duplicate_tx');
                $this->payments->save($payment);
                return new PaymentOperationResult(false, 'duplicate_tx', true, $payment, $payload);
            }

            try {
                $transaction = $this->transactionFromVerification($payment, $txHash, $payload);
                $invoice->assertConfirmable($transaction);
                $this->transactions->claim($transaction);
                $invoice->confirm($transaction, $this->clock->now());
            } catch (TransactionConflict $e) {
                $invoice->markVerificationFailed('duplicate_tx');
                $this->payments->save($payment);
                return new PaymentOperationResult(false, 'duplicate_tx', true, $payment, $payload);
            } catch (PaymentStateException $e) {
                $invoice->markManualReview($e->errorCode);
                $this->payments->save($payment);
                return new PaymentOperationResult(false, 'manual_review', false, $payment, $payload);
            }

            $this->payments->save($payment);
            $this->events->publish(new DomainEvent('payment.confirmed', array(
                'payment_id' => $payment->id(),
                'invoice_id' => $invoice->id(),
                'transaction_hash' => $txHash,
                'amount_raw' => $invoice->paidAmount()?->raw(),
            ), $this->clock->now()));

            return new PaymentOperationResult(true, 'payment_confirmed', false, $payment, $payload);
        });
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
        $amountRaw = preg_replace('/[^0-9]/', '', (string) ($verification['amount_raw'] ?? ''));
        if ($amountRaw === '') {
            throw new PaymentStateException('verified_amount_missing', 'Confirmed verification did not contain a usable amount.');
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
