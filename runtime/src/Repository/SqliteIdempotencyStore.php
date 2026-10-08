<?php
namespace CryptoPaymentRuntime\Repository;

use PDO;

final class SqliteIdempotencyStore implements IdempotencyStore {
    public function __construct(private readonly PDO $pdo) {}

    public function get(string $key): ?array {
        $s=$this->pdo->prepare('SELECT * FROM idempotency_keys WHERE idempotency_key=:k LIMIT 1'); $s->execute([':k'=>$key]);
        $r=$s->fetch(); return is_array($r)?$r:null;
    }

    public function requestHashesForPayment(string $paymentId): array {
        $stmt=$this->pdo->prepare('SELECT DISTINCT request_hash FROM idempotency_keys WHERE payment_id=:p LIMIT 2');
        $stmt->execute([':p'=>$paymentId]);
        return array_map('strval',$stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function put(string $key, string $requestHash, string $paymentId, string $createdAt): void {
        $s=$this->pdo->prepare('INSERT INTO idempotency_keys(idempotency_key,request_hash,payment_id,created_at) VALUES(:k,:h,:p,:c) ON CONFLICT(idempotency_key) DO NOTHING');
        $s->execute([':k'=>$key,':h'=>$requestHash,':p'=>$paymentId,':c'=>$createdAt]);
    }
}
