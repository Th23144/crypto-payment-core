<?php
namespace CryptoPaymentCore\Contracts;

use CryptoPaymentCore\Domain\Transaction\Transaction;

interface TransactionRepository {
    public function findByChainAndHash(string $chainCode, string $hash): ?Transaction;

    /**
     * Atomically persist a transaction reference. Implementations MUST enforce
     * uniqueness for chain + transaction hash and throw TransactionConflict
     * when the reference is already owned by a different payment.
     */
    public function claim(Transaction $transaction): void;
}
