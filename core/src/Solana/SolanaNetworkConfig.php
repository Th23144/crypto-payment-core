<?php
namespace CryptoPaymentCore\Solana;

final class SolanaNetworkConfig {
    /** @var list<string> */
    public readonly array $rpcUrls;
    public readonly string $genesisHash;
    public readonly string $commitment;
    public readonly ?string $mint;

    public function __construct(
        string|array $rpcUrls,
        string $genesisHash,
        string $commitment = 'finalized',
        ?string $mint = null
    ) {
        $input = is_array($rpcUrls) ? $rpcUrls : array($rpcUrls);
        $normalized = array();
        foreach ($input as $url) {
            $url = rtrim(trim((string) $url), '/');
            if ($url === '' || !preg_match('#^https?://#i', $url)) {
                throw new \InvalidArgumentException('Every Solana RPC URL must be a valid HTTP(S) URL.');
            }
            if (!in_array($url, $normalized, true)) {
                $normalized[] = $url;
            }
        }
        if (!$normalized) {
            throw new \InvalidArgumentException('At least one Solana RPC URL is required.');
        }

        $genesisHash = AddressCodec::normalize($genesisHash);
        if ($genesisHash === '') {
            throw new \InvalidArgumentException('A valid Solana genesis hash is required.');
        }

        $commitment = strtolower(trim($commitment));
        if (!in_array($commitment, array('confirmed','finalized'), true)) {
            throw new \InvalidArgumentException('Solana payment commitment must be confirmed or finalized.');
        }

        $mintValue = null;
        if ($mint !== null && trim($mint) !== '') {
            $mintValue = AddressCodec::normalize($mint);
            if ($mintValue === '') {
                throw new \InvalidArgumentException('A valid SPL mint is required.');
            }
        }

        $this->rpcUrls = $normalized;
        $this->genesisHash = $genesisHash;
        $this->commitment = $commitment;
        $this->mint = $mintValue;
    }
}
