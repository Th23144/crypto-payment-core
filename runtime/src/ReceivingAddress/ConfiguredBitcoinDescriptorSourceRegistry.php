<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use CryptoPaymentCore\Bitcoin\BitcoinNetworkConfig;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentRuntime\Config\RuntimeConfig;

final class ConfiguredBitcoinDescriptorSourceRegistry {
    /** @var array<string,BitcoinDescriptorSource> */
    private array $sources=[];

    public function __construct(HttpClient $http,RuntimeConfig $config) {
        foreach($config->bitcoinAssets as $row) {
            if(!is_array($row))continue;
            $descriptor=trim((string)($row['receiving_descriptor']??''));
            if($descriptor==='')continue;

            $chain=strtoupper(trim((string)($row['chain']??'BITCOIN')));
            $asset=strtoupper(trim((string)($row['asset']??'BTC')));
            $network=strtolower(trim((string)($row['network']??'mainnet')));
            $rpcChain=strtolower(trim((string)($row['rpc_chain']??'main')));
            $providers=$row['providers']??($row['rpc_urls']??($row['rpc_url']??''));
            $networkConfig=new BitcoinNetworkConfig(
                $providers,$rpcChain,$network,isset($row['confirmations'])?(int)$row['confirmations']:2
            );
            $provider=$networkConfig->providers[0];
            if(isset($row['derivation_provider'])) {
                $configured=$row['derivation_provider'];
                $derivedConfig=new BitcoinNetworkConfig(
                    [$configured],$rpcChain,$network,isset($row['confirmations'])?(int)$row['confirmations']:2
                );
                $provider=$derivedConfig->providers[0];
            }

            $key=$this->key($chain,$asset);
            if(isset($this->sources[$key])) {
                throw new \InvalidArgumentException('Duplicate Bitcoin receiving descriptor source: '.$key);
            }
            $this->sources[$key]=new BitcoinDescriptorSource(
                $http,$chain,$asset,$network,$provider,$rpcChain,$descriptor
            );
        }
    }

    public function find(string $chainCode,string $assetCode):?BitcoinDescriptorSource {
        return $this->sources[$this->key($chainCode,$assetCode)]??null;
    }

    /** @return list<BitcoinDescriptorSource> */
    public function all():array{return array_values($this->sources);}

    private function key(string $chainCode,string $assetCode):string {
        return strtoupper(trim($chainCode)).':'.strtoupper(trim($assetCode));
    }
}
