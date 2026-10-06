<?php
namespace CryptoPaymentCore\Quote;

use DateTimeImmutable;
use CryptoPaymentCore\Support\DecimalMath;

final class RateObservation {
    public function __construct(
        public readonly string $providerId,
        public readonly string $fiatPerAsset,
        public readonly DateTimeImmutable $observedAt
    ) {
        if (!preg_match('/^[A-Za-z0-9._-]{1,80}$/', $providerId)) {
            throw new \InvalidArgumentException('Invalid rate provider id.');
        }
        $parsed = DecimalMath::parse($fiatPerAsset, 18);
        if ($parsed['digits'] === '0') {
            throw new \InvalidArgumentException('Rate observation must be greater than zero.');
        }
    }
}
