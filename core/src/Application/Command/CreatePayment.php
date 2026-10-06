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
        public readonly string $fiatAmount,
        public readonly bool $allowPartial = false,
        public readonly ?int $expiresInSeconds = null,
        public readonly bool $acceptLatePayment = false,
        public readonly bool $trackOverpayment = false,
        public readonly ?string $minPartialAmountRaw = null,
        public readonly int $gracePeriodSeconds = 0,
        public readonly ?string $quoteId = null
    ) {}
}
