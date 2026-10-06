<?php
namespace CryptoPaymentCore\Quote;

final class QuoteUnavailable extends \RuntimeException {
    public function __construct(
        public readonly array $diagnostics,
        string $message = 'A reliable exchange-rate quote is unavailable.'
    ) {
        parent::__construct($message);
    }
}
