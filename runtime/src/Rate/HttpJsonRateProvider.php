<?php
namespace CryptoPaymentRuntime\Rate;

use DateTimeImmutable;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\RateProvider;
use CryptoPaymentCore\Quote\RateObservation;
use CryptoPaymentCore\Http\HttpClientException;

final class HttpJsonRateProvider implements RateProvider {
    public function __construct(
        private readonly HttpClient $http,
        private readonly string $providerId,
        private readonly string $urlTemplate,
        private readonly string $jsonPath,
        private readonly array $headers=array(),
        private readonly array $assetMap=array(),
        private readonly array $fiatMap=array(),
        private readonly int $timeoutSeconds=10
    ) {
        if(!preg_match('/^[A-Za-z0-9._-]{1,80}$/',$providerId))throw new \InvalidArgumentException('Invalid rate provider id.');
        if($jsonPath==='')throw new \InvalidArgumentException('HTTP JSON rate provider requires json_path.');
        if($timeoutSeconds<1||$timeoutSeconds>30)throw new \InvalidArgumentException('Rate-provider timeout must be between 1 and 30 seconds.');
    }

    public function id():string{return $this->providerId;}

    public function fetch(string $chainCode,string $assetCode,string $fiatCurrency,DateTimeImmutable $now):RateObservation {
        $asset=(string)($this->assetMap[strtoupper($assetCode)]??strtoupper($assetCode));
        $fiat=(string)($this->fiatMap[strtoupper($fiatCurrency)]??strtoupper($fiatCurrency));
        $url=strtr($this->urlTemplate,[
            '{chain}'=>rawurlencode(strtoupper($chainCode)),
            '{asset}'=>rawurlencode($asset),
            '{fiat}'=>rawurlencode($fiat),
        ]);
        if(!preg_match('#^https?://#i',$url))throw new \RuntimeException('Rate-provider URL must be HTTP(S).');

        $response=$this->http->get($url,$this->headers,$this->timeoutSeconds);
        if($response->statusCode<200||$response->statusCode>=300)throw new HttpClientException('Rate provider HTTP error.');

        $decoded=json_decode($response->body,true,64,JSON_THROW_ON_ERROR);
        $value=$decoded;
        foreach(explode('.',$this->jsonPath) as $segment){
            if(!is_array($value)||!array_key_exists($segment,$value))throw new \RuntimeException('Configured JSON price path was not found.');
            $value=$value[$segment];
        }

        // Exact pricing deliberately rejects JSON floating-point numbers.
        // Providers should expose the price as a JSON string/integer, or use a
        // dedicated adapter that preserves the provider's decimal representation.
        if(!is_string($value)&&!is_int($value))throw new \RuntimeException('Rate provider must return price as a JSON string or integer.');
        return new RateObservation($this->providerId,(string)$value,$now);
    }
}
