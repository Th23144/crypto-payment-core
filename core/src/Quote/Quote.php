<?php
namespace CryptoPaymentCore\Quote;

use DateTimeImmutable;
use CryptoPaymentCore\Domain\Payment\TokenAmount;

final class Quote {
    public function __construct(
        private readonly string $id,
        private readonly string $chainCode,
        private readonly string $assetCode,
        private readonly int $assetDecimals,
        private readonly ?string $assetFingerprint,
        private readonly string $fiatCurrency,
        private readonly string $fiatAmount,
        private readonly string $fiatPerAssetRate,
        private readonly string $baseAmountRaw,
        private readonly string $expectedAmountRaw,
        private readonly int $spreadBps,
        private readonly DateTimeImmutable $createdAt,
        private readonly DateTimeImmutable $expiresAt,
        private readonly array $sources,
        private readonly array $rejectedSources
    ) {
        if ($id === '' || $chainCode === '' || $assetCode === '') {
            throw new \InvalidArgumentException('Quote identity and asset are required.');
        }
        if ($expiresAt <= $createdAt) {
            throw new \InvalidArgumentException('Quote expiry must be after creation.');
        }
    }

    public function id(): string { return $this->id; }
    public function chainCode(): string { return $this->chainCode; }
    public function assetCode(): string { return $this->assetCode; }
    public function assetDecimals(): int { return $this->assetDecimals; }
    public function assetFingerprint(): ?string { return $this->assetFingerprint; }
    public function fiatCurrency(): string { return $this->fiatCurrency; }
    public function fiatAmount(): string { return $this->fiatAmount; }
    public function fiatPerAssetRate(): string { return $this->fiatPerAssetRate; }
    public function baseAmountRaw(): string { return $this->baseAmountRaw; }
    public function expectedAmountRaw(): string { return $this->expectedAmountRaw; }
    public function spreadBps(): int { return $this->spreadBps; }
    public function createdAt(): DateTimeImmutable { return $this->createdAt; }
    public function expiresAt(): DateTimeImmutable { return $this->expiresAt; }
    public function sources(): array { return $this->sources; }
    public function rejectedSources(): array { return $this->rejectedSources; }
    public function isExpired(DateTimeImmutable $now): bool { return $now > $this->expiresAt; }

    public function expectedAmount(): TokenAmount {
        return new TokenAmount($this->assetCode, $this->expectedAmountRaw, $this->assetDecimals);
    }
}
