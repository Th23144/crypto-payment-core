<?php
namespace CryptoPaymentCore\Application\Command;

final class CreatePayment {
    public function __construct(
        public readonly string $paymentId,
        public readonly string $invoiceId,
        public readonly string $externalReference,
        public readonly string $chainCode,
        public readonly string $tokenCode,
        public readonly int $tokenDecimals,
        public readonly string $expectedAmountRaw,
        public readonly string $receiverAddress,
        public readonly string $fiatCurrency,
        public readonly string $fiatAmount
    ) {}
}
