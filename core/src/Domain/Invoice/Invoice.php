<?php
namespace CryptoPaymentCore\Domain\Invoice;

use DateTimeImmutable;
use CryptoPaymentCore\Domain\Exception\PaymentStateException;
use CryptoPaymentCore\Domain\Payment\TokenAmount;
use CryptoPaymentCore\Domain\Transaction\Transaction;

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
        private readonly ?string $assetFingerprint = null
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

    public function canVerify(): bool {
        return in_array($this->status, array(InvoiceStatus::WAITING_PAYMENT, InvoiceStatus::VERIFICATION_FAILED), true);
    }

    public function markVerificationFailed(string $code): void {
        if (!$this->canVerify()) {
            throw new PaymentStateException('invalid_invoice_transition', 'Invoice cannot enter verification_failed from its current state.');
        }
        $this->status = InvoiceStatus::VERIFICATION_FAILED;
        $this->failureCode = $code;
    }

    public function markManualReview(string $code): void {
        if ($this->status === InvoiceStatus::PAID_CONFIRMED || $this->status === InvoiceStatus::CANCELLED) {
            throw new PaymentStateException('invalid_invoice_transition', 'Terminal invoice cannot enter manual review.');
        }
        $this->status = InvoiceStatus::MANUAL_REVIEW;
        $this->failureCode = $code;
    }

    public function assertConfirmable(Transaction $transaction): void {
        if ($this->status === InvoiceStatus::PAID_CONFIRMED) {
            if ($this->transactionHash !== null && hash_equals($this->transactionHash, $transaction->hash())) {
                return;
            }
            throw new PaymentStateException('settlement_reference_mismatch', 'Invoice is already confirmed with a different transaction.');
        }
        if ($this->status === InvoiceStatus::CANCELLED || $this->status === InvoiceStatus::MANUAL_REVIEW) {
            throw new PaymentStateException('invalid_invoice_transition', 'Invoice cannot be confirmed from its current state.');
        }
        if ($transaction->chainCode() !== $this->chainCode || $transaction->tokenCode() !== $this->tokenCode()) {
            throw new PaymentStateException('settlement_asset_mismatch', 'Transaction asset does not match invoice.');
        }
        if (!$transaction->amount()->isAtLeast($this->expectedAmount)) {
            throw new PaymentStateException('settlement_amount_too_low', 'Transaction amount does not satisfy invoice.');
        }
    }

    public function confirm(Transaction $transaction, DateTimeImmutable $now): void {
        $this->assertConfirmable($transaction);
        if ($this->status === InvoiceStatus::PAID_CONFIRMED) {
            return;
        }

        $this->status = InvoiceStatus::PAID_CONFIRMED;
        $this->transactionHash = $transaction->hash();
        $this->paidAmount = $transaction->amount();
        $this->paidAt = $now;
        $this->confirmedAt = $now;
        $this->failureCode = null;
    }

    public function cancel(): void {
        if ($this->status === InvoiceStatus::PAID_CONFIRMED) {
            throw new PaymentStateException('cannot_cancel_paid_invoice', 'A confirmed invoice cannot be cancelled.');
        }
        $this->status = InvoiceStatus::CANCELLED;
    }
}
