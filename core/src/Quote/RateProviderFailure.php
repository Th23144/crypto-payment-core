<?php
namespace CryptoPaymentCore\Quote;

final class RateProviderFailure extends \RuntimeException {
    public function __construct(
        public readonly string $reason,
        string $message = 'Rate provider observation was rejected.'
    ) {
        if(!preg_match('/^[a-z][a-z0-9_]{1,63}$/',$reason)) {
            throw new \InvalidArgumentException('Invalid rate-provider failure reason.');
        }
        parent::__construct($message);
    }
}
