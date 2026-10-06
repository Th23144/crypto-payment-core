<?php
namespace CryptoPaymentRuntime\Verifier;

use CryptoPaymentCore\Asset\AssetKind;
use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Evm\EvmErc20Verifier;
use CryptoPaymentCore\Evm\EvmNativeVerifier;
use CryptoPaymentCore\Evm\EvmNetworkConfig;
use CryptoPaymentCore\Solana\SolanaNativeVerifier;
use CryptoPaymentCore\Solana\SolanaNetworkConfig;
use CryptoPaymentCore\Solana\SolanaSplVerifier;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentCore\Bitcoin\BitcoinNetworkConfig;
use CryptoPaymentCore\Bitcoin\BitcoinUtxoVerifier;
use CryptoPaymentRuntime\Config\RuntimeConfig;
use CryptoPaymentRuntime\Asset\EvmPresetCatalog;

final class ConfiguredVerifierRegistry implements VerifierRegistry {
    /** @var array<string,ChainVerifier> */
    private array $verifiers = array();

    public function __construct(HttpClient $http, RuntimeConfig $config) {
        $this->verifiers[$this->key('TRON','USDT')] = new TronGridUsdtVerifier(
            $http,
            new TronNetworkConfig($config->tronApiBase, $config->tronUsdtContract, $config->tronApiKey)
        );

        $evmAssets = array_merge($config->evmAssets, EvmPresetCatalog::expand($config->evmPresets));
        foreach ($evmAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each configured EVM asset must be an object.');
            }
            $chain = strtoupper(trim((string) ($row['chain'] ?? '')));
            $asset = strtoupper(trim((string) ($row['asset'] ?? '')));
            $rpc = $row['rpc_urls'] ?? ($row['rpc_url'] ?? '');
            if (!is_array($rpc)) {
                $rpc = trim((string) $rpc);
            }
            $chainId = (int) ($row['chain_id'] ?? 0);
            $confirmations = isset($row['confirmations']) ? (int) $row['confirmations'] : 12;
            $kind = strtolower(trim((string) ($row['kind'] ?? (empty($row['contract']) ? AssetKind::NATIVE : AssetKind::TOKEN))));
            $key = $this->key($chain, $asset);

            if ($chain === '' || $asset === '' || isset($this->verifiers[$key])) {
                throw new \InvalidArgumentException('Invalid or duplicate configured EVM asset.');
            }

            if ($kind === AssetKind::NATIVE) {
                $this->verifiers[$key] = new EvmNativeVerifier(
                    $http,
                    new EvmNetworkConfig($rpc, $chainId, null, $confirmations)
                );
                continue;
            }

            if ($kind !== AssetKind::TOKEN) {
                throw new \InvalidArgumentException('Configured EVM asset kind must be native or token.');
            }

            $this->verifiers[$key] = new EvmErc20Verifier(
                $http,
                new EvmNetworkConfig($rpc, $chainId, trim((string) ($row['contract'] ?? '')), $confirmations)
            );
        }

        foreach ($config->solanaAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each configured Solana asset must be an object.');
            }
            $chain = strtoupper(trim((string) ($row['chain'] ?? 'SOLANA')));
            $asset = strtoupper(trim((string) ($row['asset'] ?? '')));
            $rpc = $row['rpc_urls'] ?? ($row['rpc_url'] ?? '');
            if (!is_array($rpc)) {
                $rpc = trim((string) $rpc);
            }
            $genesis = trim((string) ($row['genesis_hash'] ?? ''));
            $commitment = strtolower(trim((string) ($row['commitment'] ?? 'finalized')));
            $kind = strtolower(trim((string) ($row['kind'] ?? (empty($row['mint']) ? AssetKind::NATIVE : AssetKind::TOKEN))));
            $key = $this->key($chain, $asset);

            if ($chain === '' || $asset === '' || isset($this->verifiers[$key])) {
                throw new \InvalidArgumentException('Invalid or duplicate configured Solana asset.');
            }

            if ($kind === AssetKind::NATIVE) {
                $this->verifiers[$key] = new SolanaNativeVerifier(
                    $http,
                    new SolanaNetworkConfig($rpc, $genesis, $commitment, null)
                );
                continue;
            }

            if ($kind !== AssetKind::TOKEN) {
                throw new \InvalidArgumentException('Configured Solana asset kind must be native or token.');
            }

            $this->verifiers[$key] = new SolanaSplVerifier(
                $http,
                new SolanaNetworkConfig($rpc, $genesis, $commitment, trim((string) ($row['mint'] ?? '')))
            );
        }

        foreach ($config->bitcoinAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each configured Bitcoin asset must be an object.');
            }
            $chain = strtoupper(trim((string) ($row['chain'] ?? 'BITCOIN')));
            $asset = strtoupper(trim((string) ($row['asset'] ?? 'BTC')));
            $providers = $row['providers'] ?? ($row['rpc_urls'] ?? ($row['rpc_url'] ?? ''));
            $rpcChain = strtolower(trim((string) ($row['rpc_chain'] ?? 'main')));
            $network = strtolower(trim((string) ($row['network'] ?? 'mainnet')));
            $confirmations = isset($row['confirmations']) ? (int) $row['confirmations'] : 2;
            $key = $this->key($chain, $asset);
            if ($chain === '' || $asset === '' || isset($this->verifiers[$key])) {
                throw new \InvalidArgumentException('Invalid or duplicate configured Bitcoin asset.');
            }
            $this->verifiers[$key] = new BitcoinUtxoVerifier(
                $http,
                new BitcoinNetworkConfig($providers,$rpcChain,$network,$confirmations)
            );
        }
    }

    public function forAsset(string $chainCode, string $tokenCode): ChainVerifier {
        $key = $this->key($chainCode, $tokenCode);
        if (!isset($this->verifiers[$key])) {
            throw new \InvalidArgumentException('Unsupported asset: ' . $key);
        }
        return $this->verifiers[$key];
    }

    private function key(string $chainCode, string $assetCode): string {
        return strtoupper(trim($chainCode)) . ':' . strtoupper(trim($assetCode));
    }
}
