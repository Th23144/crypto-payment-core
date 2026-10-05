<?php
namespace CryptoPaymentCore\Chain;

final class VerificationRequest {
    public function __construct(
        public readonly string $transactionHash,
        public readonly string $receiverAddress,
        public readonly string $expectedAmountRaw,
        public readonly ?string $invoiceCreatedAtUtc = null
    ) {}
}
