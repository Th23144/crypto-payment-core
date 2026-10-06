<?php
namespace CryptoPaymentCore\Asset;

use InvalidArgumentException;

final class AssetDefinition {
    public function __construct(
        private readonly string $chainCode,
        private readonly string $networkCode,
        private readonly string $chainFamily,
        private readonly string $assetCode,
        private readonly int $decimals,
        private readonly string $kind,
        private readonly string $protocol,
        private readonly ?string $contractIdentifier = null,
        private readonly array $paymentUriMetadata = array()
    ) {
        if (!preg_match('/^[A-Z0-9._-]{1,40}$/', $chainCode)) {
            throw new InvalidArgumentException('Invalid chain code.');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{1,40}$/', $networkCode)) {
            throw new InvalidArgumentException('Invalid network code.');
        }
        if (!preg_match('/^[A-Z0-9._-]{1,40}$/', $chainFamily)) {
            throw new InvalidArgumentException('Invalid chain family.');
        }
        if (!preg_match('/^[A-Z0-9._-]{1,40}$/', $assetCode)) {
            throw new InvalidArgumentException('Invalid asset code.');
        }
        if ($decimals < 0 || $decimals > 30) {
            throw new InvalidArgumentException('Asset decimals must be between 0 and 30.');
        }
        if (!in_array($kind, array(AssetKind::NATIVE, AssetKind::TOKEN), true)) {
            throw new InvalidArgumentException('Invalid asset kind.');
        }
        if (!preg_match('/^[A-Z0-9._-]{1,40}$/', $protocol)) {
            throw new InvalidArgumentException('Invalid asset protocol.');
        }
        if ($kind === AssetKind::TOKEN && ($contractIdentifier === null || trim($contractIdentifier) === '')) {
            throw new InvalidArgumentException('Token assets require a contract/mint identifier.');
        }
    }

    public function id(): string { return $this->chainCode . ':' . $this->assetCode; }
    public function chainCode(): string { return $this->chainCode; }
    public function networkCode(): string { return $this->networkCode; }
    public function chainFamily(): string { return $this->chainFamily; }
    public function assetCode(): string { return $this->assetCode; }
    public function decimals(): int { return $this->decimals; }
    public function kind(): string { return $this->kind; }
    public function protocol(): string { return $this->protocol; }
    public function contractIdentifier(): ?string { return $this->contractIdentifier; }
    public function paymentUriMetadata(): array { return $this->paymentUriMetadata; }

    public function fingerprint(): string {
        return hash('sha256', implode('|', array(
            $this->chainCode,
            $this->networkCode,
            $this->chainFamily,
            $this->assetCode,
            (string) $this->decimals,
            $this->kind,
            $this->protocol,
            $this->contractIdentifier ?? '',
        )));
    }

    public function toPublicArray(): array {
        return array(
            'id' => $this->id(),
            'chain' => $this->chainCode,
            'network' => $this->networkCode,
            'family' => $this->chainFamily,
            'asset' => $this->assetCode,
            'decimals' => $this->decimals,
            'kind' => $this->kind,
            'protocol' => $this->protocol,
            'contract' => $this->contractIdentifier,
        );
    }
}
