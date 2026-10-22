<?php
namespace CryptoPaymentCore\Domain\Invoice;

use DateTimeImmutable;
use CryptoPaymentCore\Domain\Exception\PaymentStateException;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;
use CryptoPaymentCore\Support\DecimalInteger;

final class Invoice {
    private string $status;
    private ?string $transactionHash;
    private ?TokenAmount $paidAmount;
    private ?DateTimeImmutable $paidAt;
    private ?DateTimeImmutable $confirmedAt;
    private ?string $failureCode;

    public function __construct(
        private readonly string $id,
        private readonly string $chainCode,
        private readonly TokenAmount $expectedAmount,
        private readonly string $receiverAddress,
        private readonly string $fiatCurrency,
        private readonly string $fiatAmount,
        private readonly DateTimeImmutable $createdAt,
        string $status = InvoiceStatus::WAITING_PAYMENT,
        ?string $transactionHash = null,
        ?TokenAmount $paidAmount = null,
        ?DateTimeImmutable $paidAt = null,
        ?DateTimeImmutable $confirmedAt = null,
        ?string $failureCode = null,
        private readonly ?string $assetFingerprint = null,
        private readonly bool $allowPartial = false,
        private readonly ?DateTimeImmutable $expiresAt = null,
        private readonly bool $acceptLatePayment = false,
        private readonly bool $trackOverpayment = false,
        private readonly ?string $minPartialAmountRaw = null,
        private readonly int $gracePeriodSeconds = 0,
        private readonly ?string $quoteId = null
    ) {
        if ($id === '' || $chainCode === '' || $receiverAddress === '') {
            throw new \InvalidArgumentException('Invoice identity, chain, and receiver are required.');
        }
        $this->status = $status;
        $this->transactionHash = $transactionHash;
        $this->paidAmount = $paidAmount;
        $this->paidAt = $paidAt;
        $this->confirmedAt = $confirmedAt;
        $this->failureCode = $failureCode;

        if ($this->minPartialAmountRaw !== null
            && (!preg_match('/^[0-9]+$/', $this->minPartialAmountRaw) || preg_match('/^0+$/', $this->minPartialAmountRaw))) {
            throw new \InvalidArgumentException('Minimum partial amount must be a positive raw integer string.');
        }
        if ($this->minPartialAmountRaw !== null && !$this->allowPartial) {
            throw new \InvalidArgumentException('Minimum partial amount requires partial payments to be enabled.');
        }
        if ($this->minPartialAmountRaw !== null
            && DecimalInteger::compare($this->minPartialAmountRaw, $this->expectedAmount->raw()) > 0) {
            throw new \InvalidArgumentException('Minimum partial amount cannot exceed the invoice amount.');
        }
        if ($this->gracePeriodSeconds < 0 || $this->gracePeriodSeconds > 604800) {
            throw new \InvalidArgumentException('Grace period must be between 0 seconds and 7 days.');
        }
    }

    public function id(): string { return $this->id; }
    public function chainCode(): string { return $this->chainCode; }
    public function tokenCode(): string { return $this->expectedAmount->tokenCode(); }
    public function expectedAmount(): TokenAmount { return $this->expectedAmount; }
    public function receiverAddress(): string { return $this->receiverAddress; }
    public function fiatCurrency(): string { return $this->fiatCurrency; }
    public function fiatAmount(): string { return $this->fiatAmount; }
    public function createdAt(): DateTimeImmutable { return $this->createdAt; }
    public function status(): string { return $this->status; }
    public function transactionHash(): ?string { return $this->transactionHash; }
    public function paidAmount(): ?TokenAmount { return $this->paidAmount; }
    public function paidAt(): ?DateTimeImmutable { return $this->paidAt; }
    public function confirmedAt(): ?DateTimeImmutable { return $this->confirmedAt; }
    public function failureCode(): ?string { return $this->failureCode; }
    public function assetFingerprint(): ?string { return $this->assetFingerprint; }
    public function allowPartial(): bool { return $this->allowPartial; }
    public function expiresAt(): ?DateTimeImmutable { return $this->expiresAt; }
    public function acceptLatePayment(): bool { return $this->acceptLatePayment; }
    public function trackOverpayment(): bool { return $this->trackOverpayment; }
    public function minPartialAmountRaw(): ?string { return $this->minPartialAmountRaw; }
    public function gracePeriodSeconds(): int { return $this->gracePeriodSeconds; }
    public function quoteId(): ?string { return $this->quoteId; }
    public function effectiveExpiresAt(): ?DateTimeImmutable {
        if ($this->expiresAt === null) return null;
        return $this->gracePeriodSeconds > 0
            ? $this->expiresAt->modify('+' . $this->gracePeriodSeconds . ' seconds')
            : $this->expiresAt;
    }
    public function isPaid(): bool { return InvoiceStatus::paid($this->status); }

    public function remainingAmountRaw(): string {
        $paid = $this->paidAmount?->raw() ?? '0';
        return DecimalInteger::compare($paid, $this->expectedAmount->raw()) >= 0
            ? '0'
            : DecimalInteger::subtract($this->expectedAmount->raw(), $paid);
    }

    public function canVerify(): bool {
        return in_array($this->status, array(
            InvoiceStatus::WAITING_PAYMENT,
            InvoiceStatus::PARTIALLY_PAID,
            InvoiceStatus::VERIFICATION_FAILED,
            InvoiceStatus::EXPIRED,
        ), true);
    }

    public function expireIfDue(DateTimeImmutable $now): bool {
        $deadline = $this->effectiveExpiresAt();
        if ($deadline === null || $now <= $deadline) {
            return false;
        }
        if ($this->isPaid()
            || in_array($this->status, array(InvoiceStatus::CANCELLED, InvoiceStatus::MANUAL_REVIEW, InvoiceStatus::LATE_PAYMENT, InvoiceStatus::EXPIRED), true)) {
            return false;
        }
        $this->status = InvoiceStatus::EXPIRED;
        $this->failureCode = 'expired';
        return true;
    }

    public function markVerificationFailed(string $code): void {
        if (!$this->canVerify()) {
            throw new PaymentStateException('invalid_invoice_transition', 'Invoice cannot record verification failure from its current state.');
        }

        // A bad candidate transaction must not erase a previously accepted
        // partial payment or the fact that an invoice has already expired.
        if (!in_array($this->status, array(InvoiceStatus::PARTIALLY_PAID, InvoiceStatus::EXPIRED), true)) {
            $this->status = InvoiceStatus::VERIFICATION_FAILED;
        }
        $this->failureCode = $code;
    }

    public function markManualReview(string $code): void {
        if ($this->isPaid() || $this->status === InvoiceStatus::CANCELLED) {
            throw new PaymentStateException('invalid_invoice_transition', 'Terminal invoice cannot enter manual review.');
        }
        $this->status = InvoiceStatus::MANUAL_REVIEW;
        $this->failureCode = $code;
    }

    public function minimumNextTransactionRaw(): string {
        if (!$this->allowPartial) {
            return $this->expectedAmount->raw();
        }
        $remaining = $this->remainingAmountRaw();
        if ($remaining === '0') return '0';
        $floor = $this->minPartialAmountRaw ?? '1';
        return DecimalInteger::compare($remaining, $floor) < 0 ? $remaining : $floor;
    }

    public function assertConfirmable(Transaction $transaction): void {
        if ($this->isPaid()) {
            if ($this->transactionHash !== null && hash_equals($this->transactionHash, $transaction->hash())) {
                return;
            }
            throw new PaymentStateException('settlement_reference_mismatch', 'Invoice is already paid with a different settlement transaction.');
        }
        if (in_array($this->status, array(InvoiceStatus::CANCELLED, InvoiceStatus::MANUAL_REVIEW, InvoiceStatus::LATE_PAYMENT), true)) {
            throw new PaymentStateException('invalid_invoice_transition', 'Invoice cannot accept a confirmed transaction from its current state.');
        }
        if ($transaction->chainCode() !== $this->chainCode || $transaction->tokenCode() !== $this->tokenCode()) {
            throw new PaymentStateException('settlement_asset_mismatch', 'Transaction asset does not match invoice.');
        }
        if ($this->expiresAt !== null && $transaction->blockTime() === null) {
            // A confirmed chain event without an attributable block timestamp
            // cannot prove whether funds arrived before the invoice deadline.
            throw new PaymentStateException('verified_block_time_missing', 'Cannot determine when the on-chain transfer occurred.');
        }
        if ($this->expiresAt !== null && $transaction->blockTime() < $this->createdAt) {
            // No pre-invoice transfer can be assigned to a later invoice,
            // even when a provider's legacy verifier allows a clock-skew window.
            throw new PaymentStateException('verified_transfer_before_invoice', 'On-chain transfer predates invoice creation.');
        }
        if (!$this->allowPartial && !$transaction->amount()->isAtLeast($this->expectedAmount)) {
            throw new PaymentStateException('settlement_amount_too_low', 'Transaction amount does not satisfy invoice.');
        }
        if ($this->allowPartial
            && DecimalInteger::compare($transaction->amount()->raw(), $this->minimumNextTransactionRaw()) < 0) {
            throw new PaymentStateException('settlement_partial_below_minimum', 'Partial payment is below the configured minimum.');
        }
    }

    /**
     * @return string payment_partially_paid|payment_confirmed|payment_overpaid|late_payment
     */
    public function recordConfirmedTransaction(Transaction $transaction, DateTimeImmutable $now): string {
        $this->assertConfirmable($transaction);

        $deadline = $this->effectiveExpiresAt();
        // The customer's actual on-chain transfer time determines lateness,
        // not when a provider finally responded or the worker woke up.
        // A previously EXPIRED local state is reversible only by an immutable,
        // timestamped confirmed chain transaction within the original window.
        $expired = $deadline !== null
            && ($transaction->blockTime() === null
                ? ($this->status === InvoiceStatus::EXPIRED || $now > $deadline)
                : $transaction->blockTime() > $deadline);

        $currentRaw = $this->paidAmount?->raw() ?? '0';
        $aggregateRaw = DecimalInteger::add($currentRaw, $transaction->amount()->raw());
        $this->paidAmount = new TokenAmount($this->tokenCode(), $aggregateRaw, $this->expectedAmount->decimals());
        $this->transactionHash = $transaction->hash();

        if ($expired && !$this->acceptLatePayment) {
            $this->status = InvoiceStatus::LATE_PAYMENT;
            $this->failureCode = 'late_payment';
            return 'late_payment';
        }

        $comparison = DecimalInteger::compare($aggregateRaw, $this->expectedAmount->raw());
        if ($comparison < 0) {
            if (!$this->allowPartial) {
                throw new PaymentStateException('settlement_amount_too_low', 'Aggregated payment amount does not satisfy invoice.');
            }
            $this->status = InvoiceStatus::PARTIALLY_PAID;
            $this->failureCode = null;
            return 'payment_partially_paid';
        }

        $this->paidAt = $now;
        $this->confirmedAt = $now;
        $this->failureCode = null;

        if ($comparison > 0 && $this->trackOverpayment) {
            $this->status = InvoiceStatus::PAID_OVERPAID;
            return 'payment_overpaid';
        }

        $this->status = InvoiceStatus::PAID_CONFIRMED;
        return 'payment_confirmed';
    }

    public function confirm(Transaction $transaction, DateTimeImmutable $now): void {
        $this->recordConfirmedTransaction($transaction, $now);
    }

    public function cancel(): void {
        if ($this->isPaid()) {
            throw new PaymentStateException('cannot_cancel_paid_invoice', 'A confirmed invoice cannot be cancelled.');
        }
        if ($this->paidAmount !== null && DecimalInteger::compare($this->paidAmount->raw(), '0') > 0) {
            throw new PaymentStateException('cannot_cancel_funded_invoice', 'An invoice with received funds cannot be cancelled without review.');
        }
        $this->status = InvoiceStatus::CANCELLED;
    }
}
