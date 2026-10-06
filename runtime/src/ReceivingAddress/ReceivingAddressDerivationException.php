<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

final class ReceivingAddressDerivationException extends \RuntimeException {
    public function __construct(
        public readonly string $reason,
        string $message = 'Receiving-address derivation failed.'
    ) {
        if(!preg_match('/^[a-z][a-z0-9_]{1,63}$/',$reason)) {
            throw new \InvalidArgumentException('Invalid derivation failure reason.');
        }
        parent::__construct($message);
    }
}
