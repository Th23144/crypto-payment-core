<?php
namespace CryptoPaymentRuntime\ReceivingAddress;

use CryptoPaymentCore\Bitcoin\AddressCodec;
use CryptoPaymentCore\Bitcoin\BitcoinJsonRpcClient;
use CryptoPaymentCore\Contracts\HttpClient;

final class BitcoinDescriptorSource {
    private BitcoinJsonRpcClient $rpc;

    /** @param array{url:string,username:string,password:string} $provider */
    public function __construct(
        HttpClient $http,
        private readonly string $chainCode,
        private readonly string $assetCode,
        private readonly string $networkCode,
        array $provider,
        private readonly string $expectedRpcChain,
        private readonly string $descriptor
    ) {
        if(trim($descriptor)===''||strlen($descriptor)>4096) {
            throw new \InvalidArgumentException('Bitcoin receiving_descriptor must be non-empty and at most 4096 bytes.');
        }
        $this->rpc=new BitcoinJsonRpcClient($http,$provider);
    }

    public function chainCode():string{return $this->chainCode;}
    public function assetCode():string{return $this->assetCode;}
    public function networkCode():string{return $this->networkCode;}

    /**
     * @return array{canonical_descriptor:string,descriptor_fingerprint:string}
     */
    public function prepare():array {
        $this->assertNoPrivateKeyMaterialBeforeNetwork();
        try {
            $chain=$this->rpc->call('getblockchaininfo',[]);
            if(!is_array($chain)||strtolower((string)($chain['chain']??''))!==$this->expectedRpcChain) {
                throw new ReceivingAddressDerivationException(
                    'provider_chain_mismatch',
                    'Bitcoin descriptor provider is connected to the wrong chain.'
                );
            }

            $info=$this->rpc->call('getdescriptorinfo',[$this->descriptor]);
            if(!is_array($info)) {
                throw new ReceivingAddressDerivationException('invalid_descriptor','Bitcoin Core returned invalid descriptor metadata.');
            }
            if(($info['hasprivatekeys']??null)!==false) {
                throw new ReceivingAddressDerivationException(
                    'private_keys_forbidden',
                    'Receiving descriptors must not contain private keys.'
                );
            }
            if(($info['isrange']??null)!==true) {
                throw new ReceivingAddressDerivationException(
                    'descriptor_not_ranged',
                    'Receiving descriptor must be ranged.'
                );
            }
            if(($info['issolvable']??null)!==true) {
                throw new ReceivingAddressDerivationException(
                    'descriptor_unsolvable',
                    'Receiving descriptor must be solvable.'
                );
            }
            if(isset($info['multipath_expansion'])&&is_array($info['multipath_expansion'])&&count($info['multipath_expansion'])>0) {
                throw new ReceivingAddressDerivationException(
                    'multipath_not_supported',
                    'Multipath receiving descriptors are not supported by this module.'
                );
            }
            $canonical=trim((string)($info['descriptor']??''));
            if($canonical===''||strlen($canonical)>4096) {
                throw new ReceivingAddressDerivationException('invalid_descriptor','Bitcoin Core returned an invalid canonical descriptor.');
            }
            return [
                'canonical_descriptor'=>$canonical,
                'descriptor_fingerprint'=>hash(
                    'sha256',
                    $this->chainCode.'|'.$this->assetCode.'|'.$this->networkCode.'|'.$canonical
                ),
            ];
        } catch(ReceivingAddressDerivationException $e) {
            throw $e;
        } catch(\Throwable $e) {
            throw new ReceivingAddressDerivationException('provider_error','Bitcoin descriptor provider request failed.');
        }
    }

    private function assertNoPrivateKeyMaterialBeforeNetwork():void {
        $base58='1-9A-HJ-NP-Za-km-z';
        if(preg_match('/(?:xprv|tprv|yprv|Yprv|zprv|Zprv|uprv|Uprv|vprv|Vprv)['.$base58.']{20,}/',$this->descriptor)) {
            throw new ReceivingAddressDerivationException(
                'private_keys_forbidden',
                'Receiving descriptors must not contain extended private keys.'
            );
        }
        if(preg_match('/(?:^|[^'.$base58.'])(?:[5KL]['.$base58.']{50,51}|[9c]['.$base58.']{50,51})(?:$|[^'.$base58.'])/',$this->descriptor)) {
            throw new ReceivingAddressDerivationException(
                'private_keys_forbidden',
                'Receiving descriptors must not contain WIF private keys.'
            );
        }
    }

    /**
     * @param array{canonical_descriptor:string,descriptor_fingerprint:string} $prepared
     * @return list<string>
     */
    public function derive(array $prepared,int $startIndex,int $count):array {
        if($startIndex<0||$count<1||$count>100) {
            throw new \InvalidArgumentException('Invalid Bitcoin descriptor derivation range.');
        }
        $end=$startIndex+$count-1;
        if($end>2147483647) {
            throw new ReceivingAddressDerivationException(
                'index_exhausted',
                'Non-hardened Bitcoin public derivation index space is exhausted.'
            );
        }

        try {
            $result=$this->rpc->call('deriveaddresses',[
                (string)$prepared['canonical_descriptor'],
                [$startIndex,$end],
            ]);
        } catch(ReceivingAddressDerivationException $e) {
            throw $e;
        } catch(\Throwable $e) {
            throw new ReceivingAddressDerivationException('provider_error','Bitcoin address derivation RPC failed.');
        }

        if(!is_array($result)||count($result)!==$count) {
            throw new ReceivingAddressDerivationException('invalid_derived_addresses','Bitcoin Core returned an unexpected address count.');
        }
        $out=[];$seen=[];
        foreach($result as $address) {
            if(!is_string($address)) {
                throw new ReceivingAddressDerivationException('invalid_derived_addresses','Bitcoin Core returned a non-string address.');
            }
            $normalized=AddressCodec::normalize($address,$this->networkCode);
            if($normalized===''||isset($seen[$normalized])) {
                throw new ReceivingAddressDerivationException('invalid_derived_addresses','Bitcoin Core returned an invalid or duplicate address.');
            }
            $seen[$normalized]=true;$out[]=$normalized;
        }
        return $out;
    }
}
