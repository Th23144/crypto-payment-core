<?php
namespace CryptoPaymentCore\Domain\Exception;

use RuntimeException;

final class TransactionConflict extends RuntimeException {
    public function __construct(
        public readonly string $existingPaymentId,
        string $message = 'Transaction is already claimed by another payment.'
    ) {
        parent::__construct($message);
    }
}
