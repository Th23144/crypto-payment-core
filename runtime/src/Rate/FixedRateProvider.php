<?php
namespace CryptoPaymentRuntime\Rate;

use DateTimeImmutable;
use CryptoPaymentCore\Contracts\RateProvider;
use CryptoPaymentCore\Quote\RateObservation;

final class FixedRateProvider implements RateProvider {
    public function __construct(
        private readonly string $providerId,
        private readonly array $rates
    ) {
        if(!preg_match('/^[A-Za-z0-9._-]{1,80}$/',$providerId))throw new \InvalidArgumentException('Invalid rate provider id.');
    }
    public function id():string{return $this->providerId;}

    public function fetch(string $chainCode,string $assetCode,string $fiatCurrency,DateTimeImmutable $now):RateObservation {
        $exact=strtoupper($chainCode).':'.strtoupper($assetCode).'/'.strtoupper($fiatCurrency);
        $generic=strtoupper($assetCode).'/'.strtoupper($fiatCurrency);
        $value=$this->rates[$exact]??$this->rates[$generic]??null;
        if(!is_string($value)&&!is_int($value))throw new \RuntimeException('Fixed rate is unavailable for '.$exact);
        return new RateObservation($this->providerId,(string)$value,$now);
    }
}
