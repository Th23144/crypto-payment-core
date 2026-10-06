<?php
namespace CryptoPaymentRuntime\Rate;

use DateTimeImmutable;
use DateTimeZone;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\RateProvider;
use CryptoPaymentCore\Quote\RateObservation;
use CryptoPaymentCore\Quote\RateProviderFailure;

final class BitstampRateProvider implements RateProvider {
    private array $pairMap;
    private ProviderTimestampPolicy $timestampPolicy;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $providerId = 'bitstamp',
        array $pairMap = array(),
        int $maxAgeSeconds = 120,
        int $maxFutureSkewSeconds = 30,
        private readonly int $timeoutSeconds = 10
    ) {
        if(!preg_match('/^[A-Za-z0-9._-]{1,80}$/',$providerId)) throw new \InvalidArgumentException('Invalid rate provider id.');
        if($timeoutSeconds<1||$timeoutSeconds>30) throw new \InvalidArgumentException('Rate-provider timeout must be between 1 and 30 seconds.');
        $this->pairMap=$this->normalizeMap($pairMap);
        $this->timestampPolicy=new ProviderTimestampPolicy($maxAgeSeconds,$maxFutureSkewSeconds);
    }

    public function id():string{return $this->providerId;}

    public function fetch(string $chainCode,string $assetCode,string $fiatCurrency,DateTimeImmutable $now):RateObservation {
        $market=$this->pair($chainCode,$assetCode,$fiatCurrency);
        $url='https://www.bitstamp.net/api/v2/ticker/'.rawurlencode($market).'/';
        $response=$this->http->get($url,['Accept'=>'application/json'],$this->timeoutSeconds);
        if($response->statusCode<200||$response->statusCode>=300) {
            throw new RateProviderFailure('provider_http_error','Bitstamp ticker HTTP error.');
        }

        try {
            $decoded=json_decode($response->body,true,32,JSON_THROW_ON_ERROR);
        } catch(\Throwable $e) {
            throw new RateProviderFailure('invalid_response','Bitstamp ticker returned invalid JSON.');
        }
        if(!is_array($decoded)) throw new RateProviderFailure('invalid_response','Bitstamp ticker response must be an object.');

        $price=$decoded['last']??null;
        $timestamp=$decoded['timestamp']??null;
        if((!is_string($price)&&!is_int($price))||(!is_string($timestamp)&&!is_int($timestamp))) {
            throw new RateProviderFailure('invalid_response','Bitstamp ticker is missing exact last/timestamp fields.');
        }
        $timestamp=(string)$timestamp;
        if(!preg_match('/^[0-9]{1,12}$/',$timestamp)) {
            throw new RateProviderFailure('invalid_response','Bitstamp ticker timestamp is invalid.');
        }

        try {
            $observedAt=(new DateTimeImmutable('@'.$timestamp))->setTimezone(new DateTimeZone('UTC'));
            $observation=new RateObservation($this->providerId,(string)$price,$observedAt);
        } catch(RateProviderFailure $e) {
            throw $e;
        } catch(\Throwable $e) {
            throw new RateProviderFailure('invalid_response','Bitstamp ticker contains invalid price/timestamp data.');
        }
        $this->timestampPolicy->assertFresh($observedAt,$now);
        return $observation;
    }

    private function pair(string $chainCode,string $assetCode,string $fiatCurrency):string {
        $chain=strtoupper(trim($chainCode));
        $asset=strtoupper(trim($assetCode));
        $fiat=strtoupper(trim($fiatCurrency));
        $exact=$chain.':'.$asset.'/'.$fiat;
        $generic=$asset.'/'.$fiat;
        $market=$this->pairMap[$exact]??$this->pairMap[$generic]??strtolower($asset.$fiat);
        if(!preg_match('/^[a-z0-9][a-z0-9-]{2,39}$/',$market)) {
            throw new RateProviderFailure('unsupported_pair','Bitstamp market mapping is invalid.');
        }
        return $market;
    }

    private function normalizeMap(array $map):array {
        $out=[];
        foreach($map as $key=>$value) {
            if(!is_string($key)||(!is_string($value)&&!is_int($value))) throw new \InvalidArgumentException('Bitstamp pair_map must contain string mappings.');
            $out[strtoupper(trim($key))]=strtolower(trim((string)$value));
        }
        return $out;
    }
}
