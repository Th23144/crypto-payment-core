<?php
namespace CryptoPaymentRuntime\Rate;

use DateTimeImmutable;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\RateProvider;
use CryptoPaymentCore\Quote\RateObservation;
use CryptoPaymentCore\Quote\RateProviderFailure;

final class CoinbaseExchangeRateProvider implements RateProvider {
    private array $pairMap;
    private ProviderTimestampPolicy $timestampPolicy;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $providerId = 'coinbase-exchange',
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
        $product=$this->pair($chainCode,$assetCode,$fiatCurrency);
        $url='https://api.exchange.coinbase.com/products/'.rawurlencode($product).'/ticker';
        $response=$this->http->get($url,['Accept'=>'application/json'],$this->timeoutSeconds);
        if($response->statusCode<200||$response->statusCode>=300) {
            throw new RateProviderFailure('provider_http_error','Coinbase Exchange ticker HTTP error.');
        }

        try {
            $decoded=json_decode($response->body,true,32,JSON_THROW_ON_ERROR);
        } catch(\Throwable $e) {
            throw new RateProviderFailure('invalid_response','Coinbase Exchange ticker returned invalid JSON.');
        }
        if(!is_array($decoded)) throw new RateProviderFailure('invalid_response','Coinbase Exchange ticker response must be an object.');

        $price=$decoded['price']??null;
        $time=$decoded['time']??null;
        if((!is_string($price)&&!is_int($price))||!is_string($time)||trim($time)==='') {
            throw new RateProviderFailure('invalid_response','Coinbase Exchange ticker is missing exact price/time fields.');
        }
        if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,9})?(?:Z|[+-]\d{2}:\d{2})$/',$time)) {
            throw new RateProviderFailure('invalid_response','Coinbase Exchange ticker time must be RFC3339.');
        }

        try {
            $observedAt=new DateTimeImmutable($time);
            $observation=new RateObservation($this->providerId,(string)$price,$observedAt);
        } catch(\Throwable $e) {
            throw new RateProviderFailure('invalid_response','Coinbase Exchange ticker contains invalid price/time data.');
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
        $product=$this->pairMap[$exact]??$this->pairMap[$generic]??($asset.'-'.$fiat);
        if(!preg_match('/^[A-Z0-9][A-Z0-9._-]{1,39}$/',$product)) {
            throw new RateProviderFailure('unsupported_pair','Coinbase Exchange product mapping is invalid.');
        }
        return $product;
    }

    private function normalizeMap(array $map):array {
        $out=[];
        foreach($map as $key=>$value) {
            if(!is_string($key)||(!is_string($value)&&!is_int($value))) throw new \InvalidArgumentException('Coinbase pair_map must contain string mappings.');
            $out[strtoupper(trim($key))]=strtoupper(trim((string)$value));
        }
        return $out;
    }
}
