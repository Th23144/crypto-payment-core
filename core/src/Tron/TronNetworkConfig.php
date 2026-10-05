<?php
namespace CryptoPaymentCore\Tron;

use InvalidArgumentException;

final class TronNetworkConfig {
    public readonly string $apiBase;
    public readonly string $apiKey;
    public readonly string $tokenContractHex;

    public function __construct(string $apiBase, string $tokenContractAddress, string $apiKey = '') {
        $this->apiBase = rtrim(trim($apiBase), '/');
        $this->apiKey = trim($apiKey);
        $this->tokenContractHex = AddressCodec::normalizeToHex($tokenContractAddress);
        if ($this->apiBase === '') {
            throw new InvalidArgumentException('TRON API base is required.');
        }
        if ($this->tokenContractHex === '') {
            throw new InvalidArgumentException('TRC20 token contract address is invalid.');
        }
    }
}
