<?php
namespace CryptoPaymentCore\Bitcoin;

final class BitcoinNetworkConfig {
    /** @var list<array{url:string,username:string,password:string}> */
    public readonly array $providers;
    public readonly string $expectedChain;
    public readonly string $addressNetwork;
    public readonly int $minimumConfirmations;

    public function __construct(
        string|array $providers,
        string $expectedChain = 'main',
        string $addressNetwork = 'mainnet',
        int $minimumConfirmations = 2
    ) {
        $input = is_array($providers) ? $providers : array($providers);
        $normalized = array();
        foreach ($input as $provider) {
            if (is_string($provider)) {
                $row = array('url'=>$provider,'username'=>'','password'=>'');
            } elseif (is_array($provider)) {
                $row = array(
                    'url'=>(string) ($provider['url'] ?? ''),
                    'username'=>(string) ($provider['username'] ?? ''),
                    'password'=>(string) ($provider['password'] ?? ''),
                );
            } else {
                throw new \InvalidArgumentException('Invalid Bitcoin RPC provider configuration.');
            }
            $row['url'] = rtrim(trim($row['url']), '/');
            if ($row['url'] === '' || !preg_match('#^https?://#i', $row['url'])) {
                throw new \InvalidArgumentException('Every Bitcoin RPC provider requires a valid HTTP(S) URL.');
            }
            $normalized[] = $row;
        }
        if (!$normalized) throw new \InvalidArgumentException('At least one Bitcoin RPC provider is required.');

        $expectedChain = strtolower(trim($expectedChain));
        if (!in_array($expectedChain, array('main','test','signet','regtest'), true)) {
            throw new \InvalidArgumentException('Invalid Bitcoin RPC chain identity.');
        }
        $addressNetwork = strtolower(trim($addressNetwork));
        if (!in_array($addressNetwork, array('mainnet','testnet','signet','regtest'), true)) {
            throw new \InvalidArgumentException('Invalid Bitcoin address network.');
        }
        if ($minimumConfirmations < 1 || $minimumConfirmations > 10000) {
            throw new \InvalidArgumentException('Invalid Bitcoin confirmation policy.');
        }

        $this->providers=$normalized;
        $this->expectedChain=$expectedChain;
        $this->addressNetwork=$addressNetwork;
        $this->minimumConfirmations=$minimumConfirmations;
    }
}
