<?php
namespace CryptoPaymentRuntime\Verifier;

use CryptoPaymentCore\Chain\ChainVerifier;
use CryptoPaymentCore\Contracts\HttpClient;
use CryptoPaymentCore\Contracts\VerifierRegistry;
use CryptoPaymentCore\Tron\TronGridUsdtVerifier;
use CryptoPaymentCore\Tron\TronNetworkConfig;
use CryptoPaymentRuntime\Config\RuntimeConfig;

final class ConfiguredVerifierRegistry implements VerifierRegistry {
    private ChainVerifier $tronUsdt;
    public function __construct(HttpClient $http, RuntimeConfig $config) {
        $this->tronUsdt = new TronGridUsdtVerifier($http, new TronNetworkConfig($config->tronApiBase, $config->tronUsdtContract, $config->tronApiKey));
    }
    public function forAsset(string $chainCode, string $tokenCode): ChainVerifier {
        if (strtoupper($chainCode)==='TRON' && strtoupper($tokenCode)==='USDT') return $this->tronUsdt;
        throw new \InvalidArgumentException('Unsupported asset: '.strtoupper($chainCode).'/'.strtoupper($tokenCode));
    }
}
