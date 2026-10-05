<?php
namespace CryptoPaymentRuntime\Repository;

interface IdempotencyStore {
    public function get(string $key): ?array;
    public function put(string $key, string $requestHash, string $paymentId, string $createdAt): void;
}
