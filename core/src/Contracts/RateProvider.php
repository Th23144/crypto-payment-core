<?php
namespace CryptoPaymentCore\Contracts;

use DateTimeImmutable;
use CryptoPaymentCore\Quote\RateObservation;

interface RateProvider {
    public function id(): string;

    public function fetch(
        string $chainCode,
        string $assetCode,
        string $fiatCurrency,
        DateTimeImmutable $now
    ): RateObservation;
}
