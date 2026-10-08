<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Asset\AssetDefinition;

interface AssetRegistry {
    public function find(string $chainCode, string $assetCode): ?AssetDefinition;

    /** @return list<AssetDefinition> */
    public function all(): array;

    public function isValidReceiver(AssetDefinition $asset, string $address): bool;

    /** Canonical on-chain receiver identity, or '' for invalid input. */
    public function normalizeReceiver(AssetDefinition $asset, string $address): string;

    /**
     * Return the canonical transaction reference, or an empty string when invalid.
     */
    public function normalizeTransactionReference(AssetDefinition $asset, string $reference): string;
}
