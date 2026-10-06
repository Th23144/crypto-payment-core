<?php
namespace CryptoPaymentRuntime\Rate;

use DateTimeImmutable;
use CryptoPaymentCore\Quote\RateProviderFailure;

final class ProviderTimestampPolicy {
    public function __construct(
        private readonly int $maxAgeSeconds = 120,
        private readonly int $maxFutureSkewSeconds = 30
    ) {
        if($maxAgeSeconds<1||$maxAgeSeconds>86400) {
            throw new \InvalidArgumentException('Rate-provider max_age_seconds must be between 1 and 86400.');
        }
        if($maxFutureSkewSeconds<0||$maxFutureSkewSeconds>300) {
            throw new \InvalidArgumentException('Rate-provider max_future_skew_seconds must be between 0 and 300.');
        }
    }

    public function assertFresh(DateTimeImmutable $observedAt,DateTimeImmutable $now):void {
        $observed=$observedAt->getTimestamp();
        $current=$now->getTimestamp();

        if($observed>$current+$this->maxFutureSkewSeconds) {
            throw new RateProviderFailure('future_observation','Rate provider timestamp is too far in the future.');
        }
        if($observed<$current-$this->maxAgeSeconds) {
            throw new RateProviderFailure('stale_observation','Rate provider observation is stale.');
        }
    }
}
