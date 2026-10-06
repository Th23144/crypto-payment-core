<?php
namespace CryptoPaymentRuntime\Asset;

final class EvmPresetCatalog {
    public const VERSION = 1;
    public const REVIEWED_ON = '2026-10-06';

    private const PRESETS = [
        'ethereum-eth'=>[
            'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'ETH','kind'=>'native','decimals'=>18,'chain_id'=>1,
            'contract'=>null,
            'sources'=>[
                'https://eips.ethereum.org/EIPS/eip-2228',
            ],
        ],
        'ethereum-usdc'=>[
            'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'USDC','kind'=>'token','decimals'=>6,'chain_id'=>1,
            'contract'=>'0xa0b86991c6218b36c1d19d4a2e9eb0ce3606eb48',
            'sources'=>[
                'https://eips.ethereum.org/EIPS/eip-2228',
                'https://developers.circle.com/stablecoins/usdc-contract-addresses',
                'https://github.com/circlefin/skills/blob/master/plugins/circle/skills/use-usdc/SKILL.md',
            ],
        ],
        'ethereum-usdt'=>[
            'chain'=>'ETHEREUM','network'=>'mainnet','asset'=>'USDT','kind'=>'token','decimals'=>6,'chain_id'=>1,
            'contract'=>'0xdac17f958d2ee523a2206206994597c13d831ec7',
            'sources'=>[
                'https://eips.ethereum.org/EIPS/eip-2228',
                'https://tether.to/en/supported-protocols/',
                'https://etherscan.io/token/0xdac17f958d2ee523a2206206994597c13d831ec7',
            ],
        ],
        'base-eth'=>[
            'chain'=>'BASE','network'=>'mainnet','asset'=>'ETH','kind'=>'native','decimals'=>18,'chain_id'=>8453,
            'contract'=>null,
            'sources'=>[
                'https://docs.base.org/base-chain/api-reference/ethereum-json-rpc-api/eth_chainId',
            ],
        ],
        'base-usdc'=>[
            'chain'=>'BASE','network'=>'mainnet','asset'=>'USDC','kind'=>'token','decimals'=>6,'chain_id'=>8453,
            'contract'=>'0x833589fcd6edb6e08f4c7c32d4f71b54bda02913',
            'sources'=>[
                'https://docs.base.org/base-chain/api-reference/ethereum-json-rpc-api/eth_chainId',
                'https://developers.circle.com/stablecoins/usdc-contract-addresses',
                'https://github.com/circlefin/skills/blob/master/plugins/circle/skills/use-usdc/SKILL.md',
            ],
        ],
        'arbitrum-eth'=>[
            'chain'=>'ARBITRUM','network'=>'mainnet','asset'=>'ETH','kind'=>'native','decimals'=>18,'chain_id'=>42161,
            'contract'=>null,
            'sources'=>[
                'https://docs.arbitrum.io/for-devs/dev-tools-and-resources/chain-info',
            ],
        ],
        'arbitrum-usdc'=>[
            'chain'=>'ARBITRUM','network'=>'mainnet','asset'=>'USDC','kind'=>'token','decimals'=>6,'chain_id'=>42161,
            'contract'=>'0xaf88d065e77c8cc2239327c5edb3a432268e5831',
            'sources'=>[
                'https://docs.arbitrum.io/for-devs/dev-tools-and-resources/chain-info',
                'https://developers.circle.com/stablecoins/usdc-contract-addresses',
                'https://github.com/circlefin/skills/blob/master/plugins/circle/skills/use-usdc/SKILL.md',
            ],
        ],
    ];

    /** @return list<array> */
    public static function publicCatalog():array {
        $out=[];
        foreach(self::PRESETS as $id=>$preset) {
            $row=$preset;
            $row['id']=$id;
            $row['reviewed_on']=self::REVIEWED_ON;
            $row['catalog_version']=self::VERSION;
            $out[]=$row;
        }
        return $out;
    }

    /** @param list<array> $configured @return list<array> */
    public static function expand(array $configured):array {
        $out=[];
        foreach($configured as $entry) {
            if(!is_array($entry)||array_is_list($entry)) {
                throw new \InvalidArgumentException('Each CPC_EVM_PRESETS_JSON item must be an object.');
            }
            $allowed=['preset'=>true,'rpc_url'=>true,'rpc_urls'=>true,'confirmations'=>true];
            foreach(array_keys($entry) as $key) {
                if(!isset($allowed[$key])) {
                    throw new \InvalidArgumentException('EVM preset entries may only configure preset, rpc_url/rpc_urls, and confirmations.');
                }
            }

            $id=strtolower(trim((string)($entry['preset']??'')));
            if($id===''||!isset(self::PRESETS[$id])) {
                throw new \InvalidArgumentException('Unknown EVM preset: '.$id);
            }
            $hasSingle=array_key_exists('rpc_url',$entry);
            $hasMany=array_key_exists('rpc_urls',$entry);
            if($hasSingle===$hasMany) {
                throw new \InvalidArgumentException('EVM preset requires exactly one of rpc_url or rpc_urls.');
            }
            if(!array_key_exists('confirmations',$entry)||(!is_int($entry['confirmations'])&&!(is_string($entry['confirmations'])&&ctype_digit($entry['confirmations'])))) {
                throw new \InvalidArgumentException('EVM preset requires an explicit integer confirmations policy.');
            }
            $confirmations=(int)$entry['confirmations'];
            if($confirmations<1||$confirmations>100000) {
                throw new \InvalidArgumentException('EVM preset confirmations must be between 1 and 100000.');
            }

            $row=self::PRESETS[$id];
            unset($row['sources']);
            $row['confirmations']=$confirmations;
            $row['preset']=$id;
            if($hasMany) {
                if(!is_array($entry['rpc_urls'])||!array_is_list($entry['rpc_urls'])||count($entry['rpc_urls'])<1) {
                    throw new \InvalidArgumentException('EVM preset rpc_urls must be a non-empty JSON array.');
                }
                $row['rpc_urls']=$entry['rpc_urls'];
            } else {
                $row['rpc_url']=$entry['rpc_url'];
            }
            $out[]=$row;
        }
        return $out;
    }
}
