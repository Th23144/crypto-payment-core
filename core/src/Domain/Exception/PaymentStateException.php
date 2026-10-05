<?php
namespace CryptoPaymentCore\Domain\Exception;

use RuntimeException;

final class PaymentStateException extends RuntimeException {
    public function __construct(
        public readonly string $errorCode,
        string $message
    ) {
        parent::__construct($message);
    }
}
