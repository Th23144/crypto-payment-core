<?php
namespace CryptoPaymentCore\Domain\Transaction;

use DateTimeImmutable;
use CryptoPaymentCore\Domain\Payment\TokenAmount;

final class Transaction {
    public function __construct(
        private readonly string $paymentId,
        private readonly string $invoiceId,
        private readonly string $chainCode,
        private readonly string $hash,
        private readonly TokenAmount $amount,
        private readonly string $fromAddress,
        private readonly string $toAddress,
        private readonly ?int $blockNumber,
        private readonly ?DateTimeImmutable $blockTime,
        private readonly array $providerPayload,
        private readonly DateTimeImmutable $createdAt
    ) {
        if ($paymentId === '' || $invoiceId === '' || $chainCode === '' || $hash === '') {
            throw new \InvalidArgumentException('Transaction identity fields are required.');
        }
    }

    public function paymentId(): string { return $this->paymentId; }
    public function invoiceId(): string { return $this->invoiceId; }
    public function chainCode(): string { return $this->chainCode; }
    public function tokenCode(): string { return $this->amount->tokenCode(); }
    public function hash(): string { return $this->hash; }
    public function amount(): TokenAmount { return $this->amount; }
    public function fromAddress(): string { return $this->fromAddress; }
    public function toAddress(): string { return $this->toAddress; }
    public function blockNumber(): ?int { return $this->blockNumber; }
    public function blockTime(): ?DateTimeImmutable { return $this->blockTime; }
    public function providerPayload(): array { return $this->providerPayload; }
    public function createdAt(): DateTimeImmutable { return $this->createdAt; }
}
