<?php
namespace CryptoPaymentCore\Chain;

/**
 * A provider-reported transfer candidate, NOT proof of invoice payment.
 * Consumers MUST re-verify by tx hash against an immutable invoice context.
 */
final class IncomingTransferCandidate {
    public function __construct(
        public readonly string $chainCode,
        public readonly string $tokenCode,
        public readonly string $transactionHash,
        public readonly string $fromAddress,
        public readonly string $toAddress,
        public readonly string $tokenContractHex,
        public readonly string $amountRaw,
        public readonly int $blockTimestampMilliseconds
    ) {}
}
