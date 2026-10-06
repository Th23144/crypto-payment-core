<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use DateTimeImmutable;

interface ReceivingAddressStore {
    public function register(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        string $address,
        ?string $label,
        DateTimeImmutable $now
    ): array;

    public function reserve(
        string $chainCode,
        string $assetCode,
        string $paymentId,
        DateTimeImmutable $now
    ): ?array;

    public function findByPaymentId(string $paymentId): ?array;

    /** @return list<array> */
    public function all(int $limit = 500): array;

    public function retire(string $addressId, DateTimeImmutable $now): bool;
}
