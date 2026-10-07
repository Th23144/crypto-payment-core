<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

final class ReceivingAddressInventoryException extends \RuntimeException {
    public function __construct(
        public readonly string $reason,
        string $message
    ) {
        parent::__construct($message);
    }
}
