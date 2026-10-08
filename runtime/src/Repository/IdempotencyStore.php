<?php
namespace CryptoPaymentRuntime\Repository;

interface IdempotencyStore {
    public function get(string $key): ?array;
    /** @return list<string> */
    public function requestHashesForPayment(string $paymentId): array;
    public function put(string $key, string $requestHash, string $paymentId, string $createdAt): void;
}
