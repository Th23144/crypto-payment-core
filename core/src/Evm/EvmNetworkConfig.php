<?php
namespace CryptoPaymentCore\Evm;

use InvalidArgumentException;

final class EvmNetworkConfig {
    /** @var list<string> */
    public readonly array $rpcUrls;
    public readonly string $rpcUrl;
    public readonly int $chainId;
    public readonly ?string $tokenContract;
    public readonly int $minimumConfirmations;

    public function __construct(string|array $rpcUrls, int $chainId, ?string $tokenContract = null, int $minimumConfirmations = 12) {
        $input = is_array($rpcUrls) ? $rpcUrls : array($rpcUrls);
        $normalized = array();
        foreach ($input as $url) {
            $url = rtrim(trim((string) $url), '/');
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                throw new InvalidArgumentException('Every EVM RPC URL must be a valid HTTP(S) URL.');
            }
            if (!in_array($url, $normalized, true)) {
                $normalized[] = $url;
            }
        }
        if (!$normalized) {
            throw new InvalidArgumentException('At least one EVM RPC URL is required.');
        }
        if ($chainId <= 0) {
            throw new InvalidArgumentException('EVM chain ID must be positive.');
        }

        $contract = null;
        if ($tokenContract !== null && trim($tokenContract) !== '') {
            $contract = AddressCodec::normalize($tokenContract);
            if ($contract === '') {
                throw new InvalidArgumentException('A valid ERC-20 contract address is required.');
            }
        }

        if ($minimumConfirmations < 1 || $minimumConfirmations > 100000) {
            throw new InvalidArgumentException('Invalid EVM confirmation policy.');
        }

        $this->rpcUrls = $normalized;
        $this->rpcUrl = $normalized[0];
        $this->chainId = $chainId;
        $this->tokenContract = $contract;
        $this->minimumConfirmations = $minimumConfirmations;
    }
}
