<?php
namespace CryptoPaymentRuntime\Rate;

use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Quote\QuoteEngine;
use CryptoPaymentRuntime\Config\RuntimeConfig;

final class ConfiguredRateProviderFactory {
    public static function engine(RuntimeConfig $config,HttpClient $http):?QuoteEngine {
        if(!$config->rateProviders)return null;
        $providers=[];$ids=[];
        foreach($config->rateProviders as $row){
            if(!is_array($row))throw new \InvalidArgumentException('Each CPC_RATE_PROVIDERS_JSON item must be an object.');
            $id=trim((string)($row['id']??''));
            $type=strtolower(trim((string)($row['type']??'')));
            if($id===''||isset($ids[$id]))throw new \InvalidArgumentException('Rate-provider ids must be non-empty and unique.');
            $ids[$id]=true;

            if($type==='fixed'){
                $rates=$row['rates']??null;
                if(!is_array($rates))throw new \InvalidArgumentException('Fixed rate provider requires a rates object.');
                $providers[]=new FixedRateProvider($id,$rates);
                continue;
            }
            if($type==='http_json'){
                $headers=$row['headers']??array();
                $assetMap=$row['asset_map']??array();
                $fiatMap=$row['fiat_map']??array();
                if(!is_array($headers)||!is_array($assetMap)||!is_array($fiatMap))throw new \InvalidArgumentException('HTTP JSON rate-provider maps/headers must be objects.');
                $providers[]=new HttpJsonRateProvider(
                    $http,$id,(string)($row['url_template']??''),(string)($row['json_path']??''),
                    $headers,$assetMap,$fiatMap,(int)($row['timeout_seconds']??10)
                );
                continue;
            }
            if($type==='coinbase_exchange'){
                $pairMap=$row['pair_map']??array();
                if(!is_array($pairMap))throw new \InvalidArgumentException('Coinbase Exchange pair_map must be an object.');
                $providers[]=new CoinbaseExchangeRateProvider(
                    $http,$id,$pairMap,(int)($row['max_age_seconds']??120),
                    (int)($row['max_future_skew_seconds']??30),(int)($row['timeout_seconds']??10)
                );
                continue;
            }
            if($type==='bitstamp'){
                $pairMap=$row['pair_map']??array();
                if(!is_array($pairMap))throw new \InvalidArgumentException('Bitstamp pair_map must be an object.');
                $providers[]=new BitstampRateProvider(
                    $http,$id,$pairMap,(int)($row['max_age_seconds']??120),
                    (int)($row['max_future_skew_seconds']??30),(int)($row['timeout_seconds']??10)
                );
                continue;
            }
            throw new \InvalidArgumentException('Unsupported rate-provider type: '.$type);
        }
        return new QuoteEngine($providers,$config->quoteMinimumSources,$config->quoteMaxDeviationBps);
    }
}
