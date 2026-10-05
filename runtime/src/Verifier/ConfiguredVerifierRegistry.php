<?php
namespace CryptoPaymentRuntime\Verifier;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Evm\EvmErc20Verifier;
use CryptoPaymentCore\Evm\EvmNetworkConfig;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Config\RuntimeConfig;

final class ConfiguredVerifierRegistry implements VerifierRegistry {
    /** @var array<string,ChainVerifier> */
    private array $verifiers = array();

    public function __construct(HttpClient $http, RuntimeConfig $config) {
        $this->verifiers[$this->key('TRON','USDT')] = new TronGridUsdtVerifier(
            $http,
            new TronNetworkConfig($config->tronApiBase, $config->tronUsdtContract, $config->tronApiKey)
        );

        foreach ($config->evmAssets as $row) {
            if (!is_array($row)) {
                throw new \InvalidArgumentException('Each configured EVM asset must be an object.');
            }
            $chain = strtoupper(trim((string) ($row['chain'] ?? '')));
            $asset = strtoupper(trim((string) ($row['asset'] ?? '')));
            $rpc = trim((string) ($row['rpc_url'] ?? ''));
            $chainId = (int) ($row['chain_id'] ?? 0);
            $contract = trim((string) ($row['contract'] ?? ''));
            $confirmations = isset($row['confirmations']) ? (int) $row['confirmations'] : 12;
            $key = $this->key($chain, $asset);
            if ($chain === '' || $asset === '' || isset($this->verifiers[$key])) {
                throw new \InvalidArgumentException('Invalid or duplicate configured EVM asset.');
            }
            $this->verifiers[$key] = new EvmErc20Verifier(
                $http,
                new EvmNetworkConfig($rpc, $chainId, $contract, $confirmations)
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
