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
        string $networkCode,
        string $paymentId,
        DateTimeImmutable $now
    ): ?array;

    public function findByPaymentId(string $paymentId): ?array;

    /**
     * @param list<array{address:string,label:?string}> $entries
     * @return array{created:int,existing:int,rows:list<array>}
     */
    public function registerMany(
        string $chainCode,
        string $assetCode,
        string $networkCode,
        array $entries,
        DateTimeImmutable $now
    ): array;

    /** @return array{available:int,assigned:int,retired:int,total:int} */
    public function counts(string $chainCode, string $assetCode, ?string $networkCode = null): array;

    /** @return list<array{chain:string,asset:string,network:string,available:int,assigned:int,retired:int,total:int}> */
    public function summaries(): array;

    /** @return list<array> */
    public function all(int $limit = 500): array;

    public function retire(string $addressId, DateTimeImmutable $now): bool;
}
