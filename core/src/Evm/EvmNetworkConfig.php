<?php
namespace CryptoPaymentCore\Evm;

use InvalidArgumentException;

final class EvmNetworkConfig {
    public readonly string $rpcUrl;
    public readonly int $chainId;
    public readonly ?string $tokenContract;
    public readonly int $minimumConfirmations;

    public function __construct(string $rpcUrl, int $chainId, ?string $tokenContract = null, int $minimumConfirmations = 12) {
        $rpcUrl = rtrim(trim($rpcUrl), '/');
        if ($rpcUrl === '' || !preg_match('#^https?://#i', $rpcUrl)) {
            throw new InvalidArgumentException('A valid EVM RPC URL is required.');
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

        $this->rpcUrl = $rpcUrl;
        $this->chainId = $chainId;
        $this->tokenContract = $contract;
        $this->minimumConfirmations = $minimumConfirmations;
    }
}
