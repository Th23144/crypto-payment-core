# Reviewed EVM asset presets

**Catalog version:** 1  
**Reviewed:** 2026-10-06

These presets are an opt-in convenience layer over the existing generic EVM
configuration. They lock **asset identity** only. They do not choose a provider,
do not imply provider trust, and do not select a universal finality policy.

## Initial reviewed catalog

| Preset | Chain | Chain ID | Asset | Decimals | Contract |
| --- | --- | ---: | --- | ---: | --- |
| `ethereum-eth` | Ethereum Mainnet | 1 | ETH | 18 | native |
| `ethereum-usdc` | Ethereum Mainnet | 1 | USDC | 6 | `0xA0b86991c6218b36c1d19D4a2e9Eb0cE3606eB48` |
| `ethereum-usdt` | Ethereum Mainnet | 1 | USDT | 6 | `0xdAC17F958D2ee523a2206206994597C13D831ec7` |
| `base-eth` | Base Mainnet | 8453 | ETH | 18 | native |
| `base-usdc` | Base Mainnet | 8453 | USDC | 6 | `0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913` |
| `arbitrum-eth` | Arbitrum One | 42161 | ETH | 18 | native |
| `arbitrum-usdc` | Arbitrum One | 42161 | USDC | 6 | `0xaf88d065e77c8cC2239327C5EDb3A432268e5831` |

## Evidence

Chain identity:

- Ethereum Mainnet chain ID 1:
  https://eips.ethereum.org/EIPS/eip-2228
- Base Mainnet chain ID 8453:
  https://docs.base.org/base-chain/api-reference/ethereum-json-rpc-api/eth_chainId
- Arbitrum One chain ID 42161 and native ETH:
  https://docs.arbitrum.io/for-devs/dev-tools-and-resources/chain-info

USDC:

- Circle canonical contract addresses:
  https://developers.circle.com/stablecoins/usdc-contract-addresses
- Circle's official integration material documents USDC as 6 decimals:
  https://github.com/circlefin/skills/blob/master/plugins/circle/skills/use-usdc/SKILL.md

Ethereum USDT:

- Tether supported-protocol contract source:
  https://tether.to/en/supported-protocols/
- Verified token metadata / 6 decimals:
  https://etherscan.io/token/0xdac17f958d2ee523a2206206994597c13d831ec7

## Configuration contract

A preset entry accepts only:

- `preset`
- `rpc_url` **or** `rpc_urls`
- `confirmations`

Any attempt to supply `chain`, `chain_id`, `asset`, `decimals`,
`contract`, `kind`, or another identity override is rejected.

The operator must explicitly supply a positive confirmation policy. The preset
does not encode a recommendation because confirmation counts and economic
finality are not interchangeable across Ethereum L1, Base, and Arbitrum.

Example:

```json
[
  {
    "preset": "ethereum-usdc",
    "rpc_urls": [
      "https://eth-rpc-a.example",
      "https://eth-rpc-b.example"
    ],
    "confirmations": 12
  }
]
```

## Security boundary

- Presets do not contain API keys or RPC endpoints.
- `GET /v1/evm-presets` exposes only public reviewed metadata and evidence.
- The existing verifier still calls `eth_chainId` and fails closed when the
  provider is connected to the wrong chain.
- Asset identity is still snapshotted into a Payment so later configuration
  drift fails closed.
- Custom EVM configuration remains available; a duplicate custom+preset
  `chain + asset` definition is rejected rather than silently choosing one.

A new chain/token must not be added merely because it appears in a community
token list. Chain identity and token contract/decimals require reviewed
first-party or authoritative evidence before entering this catalog.
