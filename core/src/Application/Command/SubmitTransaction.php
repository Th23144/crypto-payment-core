<?php
namespace CryptoPaymentCore\Application\Command;

final class SubmitTransaction {
    public function __construct(
        public readonly string $paymentId,
        public readonly string $transactionHash
    ) {}
}
