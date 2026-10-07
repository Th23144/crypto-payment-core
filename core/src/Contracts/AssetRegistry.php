<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Asset\AssetDefinition;

interface AssetRegistry {
    public function find(string $chainCode, string $assetCode): ?AssetDefinition;

    /** @return list<AssetDefinition> */
    public function all(): array;

    /**
     * Return a canonical, externally usable receiver address, or an empty
     * string when invalid for the asset/network.
     */
    public function normalizeReceiver(AssetDefinition $asset, string $address): string;

    public function isValidReceiver(AssetDefinition $asset, string $address): bool;

    /**
     * Return the canonical transaction reference, or an empty string when invalid.
     */
    public function normalizeTransactionReference(AssetDefinition $asset, string $reference): string;
}
