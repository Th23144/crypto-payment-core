<?php
namespace CryptoPaymentRuntime\Asset;

use CryptoPaymentCore\Asset\AssetDefinition;
use CryptoPaymentCore\Asset\AssetKind;
use CryptoPaymentCore\Chain\ChainFamily;
use CryptoPaymentCore\Contracts\AssetRegistry;
use CryptoPaymentCore\Evm\AddressCodec as EvmAddressCodec;
use CryptoPaymentCore\Evm\TransactionReference as EvmTransactionReference;
use CryptoPaymentCore\Solana\AddressCodec as SolanaAddressCodec;
use CryptoPaymentCore\Solana\TransactionReference as SolanaTransactionReference;
use CryptoPaymentCore\Tron\AddressCodec as TronAddressCodec;
use CryptoPaymentCore\Bitcoin\AddressCodec as BitcoinAddressCodec;
use CryptoPaymentCore\Bitcoin\TransactionReference as BitcoinTransactionReference;
use CryptoPaymentRuntime\Config\RuntimeConfig;

final class ConfiguredAssetRegistry implements AssetRegistry {
    /** @var array<string,AssetDefinition> */
    private array $assets = array();

    /** @var array<string,array{network:string,family:string}> */
    private array $chainIdentities = array();

    public function __construct(RuntimeConfig $config) {
        $this->register(new AssetDefinition(
            'TRON','mainnet',ChainFamily::TRON,'USDT',6,
            AssetKind::TOKEN,'TRC20',$config->tronUsdtContract
        ));

        $evmAssets = array_merge($config->evmAssets, EvmPresetCatalog::expand($config->evmPresets));
        foreach ($evmAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each CPC_EVM_ASSETS_JSON item must be an object.');
            }

            $chain = strtoupper(trim((string) ($row['chain'] ?? '')));
            $network = trim((string) ($row['network'] ?? 'mainnet'));
            $asset = strtoupper(trim((string) ($row['asset'] ?? '')));
            $decimals = isset($row['decimals']) ? (int) $row['decimals'] : -1;
            $kind = strtolower(trim((string) ($row['kind'] ?? (empty($row['contract']) ? AssetKind::NATIVE : AssetKind::TOKEN))));

            if ($kind === AssetKind::NATIVE) {
                if (!empty($row['contract'])) {
                    throw new \InvalidArgumentException('Native EVM assets must not define a token contract.');
                }
                $this->register(new AssetDefinition(
                    $chain,$network,ChainFamily::EVM,$asset,$decimals,
                    AssetKind::NATIVE,'EVM_NATIVE',null,
                    ['chain_id'=>(int)($row['chain_id']??0)]
                ));
                continue;
            }

            if ($kind !== AssetKind::TOKEN) {
                throw new \InvalidArgumentException('Configured EVM asset kind must be native or token.');
            }

            $contract = EvmAddressCodec::normalize((string) ($row['contract'] ?? ''));
            if ($contract === '') {
                throw new \InvalidArgumentException('Configured EVM ERC-20 asset has an invalid contract address.');
            }
            $this->register(new AssetDefinition(
                $chain,$network,ChainFamily::EVM,$asset,$decimals,
                AssetKind::TOKEN,'ERC20',$contract,
                ['chain_id'=>(int)($row['chain_id']??0)]
            ));
        }

        foreach ($config->solanaAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each CPC_SOLANA_ASSETS_JSON item must be an object.');
            }

            $chain = strtoupper(trim((string) ($row['chain'] ?? 'SOLANA')));
            $network = trim((string) ($row['network'] ?? 'mainnet-beta'));
            $asset = strtoupper(trim((string) ($row['asset'] ?? '')));
            $decimals = isset($row['decimals']) ? (int) $row['decimals'] : -1;
            $kind = strtolower(trim((string) ($row['kind'] ?? (empty($row['mint']) ? AssetKind::NATIVE : AssetKind::TOKEN))));

            if ($kind === AssetKind::NATIVE) {
                if (!empty($row['mint'])) {
                    throw new \InvalidArgumentException('Native SOL assets must not define an SPL mint.');
                }
                $this->register(new AssetDefinition(
                    $chain,$network,ChainFamily::SOLANA,$asset,$decimals,
                    AssetKind::NATIVE,'SOLANA_NATIVE',null
                ));
                continue;
            }

            if ($kind !== AssetKind::TOKEN) {
                throw new \InvalidArgumentException('Configured Solana asset kind must be native or token.');
            }

            $mint = SolanaAddressCodec::normalize((string) ($row['mint'] ?? ''));
            if ($mint === '') {
                throw new \InvalidArgumentException('Configured SPL asset has an invalid mint.');
            }
            $this->register(new AssetDefinition(
                $chain,$network,ChainFamily::SOLANA,$asset,$decimals,
                AssetKind::TOKEN,'SPL',$mint
            ));
        }

        foreach ($config->bitcoinAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each CPC_BITCOIN_ASSETS_JSON item must be an object.');
            }
            $chain = strtoupper(trim((string) ($row['chain'] ?? 'BITCOIN')));
            $network = strtolower(trim((string) ($row['network'] ?? 'mainnet')));
            $asset = strtoupper(trim((string) ($row['asset'] ?? 'BTC')));
            $decimals = isset($row['decimals']) ? (int) $row['decimals'] : 8;
            $kind = strtolower(trim((string) ($row['kind'] ?? AssetKind::NATIVE)));
            if ($kind !== AssetKind::NATIVE || !empty($row['contract']) || !empty($row['mint'])) {
                throw new \InvalidArgumentException('Bitcoin-family payment assets are native UTXO assets.');
            }
            $this->register(new AssetDefinition(
                $chain,$network,ChainFamily::BITCOIN,$asset,$decimals,
                AssetKind::NATIVE,'UTXO',null
            ));
        }
    }

    public function find(string $chainCode, string $assetCode): ?AssetDefinition {
        return $this->assets[$this->key($chainCode, $assetCode)] ?? null;
    }

    public function all(): array {
        return array_values($this->assets);
    }

    public function normalizeReceiver(AssetDefinition $asset, string $address): string {
        return match ($asset->chainFamily()) {
            ChainFamily::TRON => ($hex = TronAddressCodec::normalizeToHex($address)) !== ''
                ? TronAddressCodec::hexToBase58Check($hex)
                : '',
            ChainFamily::EVM => EvmAddressCodec::normalize($address),
            ChainFamily::SOLANA => SolanaAddressCodec::normalize($address),
            ChainFamily::BITCOIN => BitcoinAddressCodec::normalize($address, $asset->networkCode()),
            default => '',
        };
    }

    public function isValidReceiver(AssetDefinition $asset, string $address): bool {
        return $this->normalizeReceiver($asset, $address) !== '';
    }

    public function normalizeTransactionReference(AssetDefinition $asset, string $reference): string {
        if ($asset->chainFamily() === ChainFamily::TRON) {
            $reference = strtolower(trim($reference));
            if (str_starts_with($reference, '0x')) {
                $reference = substr($reference, 2);
            }
            return preg_match('/^[a-f0-9]{64}$/', $reference) ? $reference : '';
        }
        if ($asset->chainFamily() === ChainFamily::EVM) {
            return EvmTransactionReference::normalize($reference);
        }
        if ($asset->chainFamily() === ChainFamily::SOLANA) {
            return SolanaTransactionReference::normalize($reference);
        }
        if ($asset->chainFamily() === ChainFamily::BITCOIN) {
            return BitcoinTransactionReference::normalize($reference);
        }
        return '';
    }

    private function register(AssetDefinition $asset): void {
        $chain = strtoupper(trim($asset->chainCode()));
        $identity = array('network'=>$asset->networkCode(),'family'=>$asset->chainFamily());
        if (isset($this->chainIdentities[$chain])) {
            $existing = $this->chainIdentities[$chain];
            if ($existing['network'] !== $identity['network'] || $existing['family'] !== $identity['family']) {
                throw new \InvalidArgumentException(
                    'A chain code must identify exactly one network and chain family: ' . $chain
                );
            }
        } else {
            $this->chainIdentities[$chain] = $identity;
        }

        $key = $this->key($asset->chainCode(), $asset->assetCode());
        if (isset($this->assets[$key])) {
            throw new \InvalidArgumentException('Duplicate configured asset: ' . $key);
        }
        $this->assets[$key] = $asset;
    }

    private function key(string $chainCode, string $assetCode): string {
        return strtoupper(trim($chainCode)) . ':' . strtoupper(trim($assetCode));
    }
}
