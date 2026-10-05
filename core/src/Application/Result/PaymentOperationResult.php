<?php
namespace CryptoPaymentCore\Application\Result;

use CryptoPaymentCore\Domain\Payment\Payment;

final class PaymentOperationResult {
    public function __construct(
        public readonly bool $ok,
        public readonly string $code,
        public readonly bool $retryable,
        public readonly Payment $payment,
        public readonly ?array $verification = null
    ) {}
}
