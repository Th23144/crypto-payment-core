# Wallet launch compatibility

**Reviewed:** 2026-10-06

This document separates protocol-standard payment URIs from wallet-vendor launch
links. A vendor launch is never allowed to replace the canonical Payment Request
URI or QR payload.

## Current reviewed behavior

| Wallet | Payment family | Project behavior | Evidence level |
| --- | --- | --- | --- |
| Trust Wallet | Bitcoin mainnet | Emit explicit `https://link.trustwallet.com/send` launch using UAI `c0`. | Official documentation contract reviewed; not device-certified by CI. |
| Trust Wallet | Ethereum mainnet native | Emit explicit Trust Wallet launch using UAI `c60`. | Official documentation contract reviewed; not device-certified by CI. |
| Trust Wallet | Ethereum mainnet ERC-20 | Emit explicit Trust Wallet launch using `c60_t<contract>`. | Official documentation contract reviewed; not device-certified by CI. |
| Trust Wallet | TRON mainnet TRC-20 | Emit explicit Trust Wallet launch using `c195_t<contract>`. Core still reports TRON's standard request as `address_only`. | Official documentation contract reviewed; not device-certified by CI. |
| Phantom | Solana Pay | Keep the standard `solana:` transfer-request URI. Do not fabricate a Phantom-only stateless payment URL. | Solana Pay lists Phantom as supporting wallet; Phantom's own transaction deeplinks are session/encryption based. |
| MetaMask | EVM / Solana mobile | Do not emit a project-invented static payment URL. A future explicit integration should use the current MetaMask Connect path or another reviewed official contract. | Current MetaMask developer guidance reviewed. |

## Primary references

- Trust Wallet deep linking: https://developer.trustwallet.com/developer/develop-for-trust/deeplinking
- Trust Wallet Universal Asset ID: https://developer.trustwallet.com/developer/new-asset/universal_asset_id
- Solana Pay: https://solana.com/docs/tools/solana-pay
- Phantom sign-and-send deeplink contract: https://github.com/phantom/docs/blob/master/phantom-deeplinks/provider-methods/signandsendtransaction.md
- MetaMask Connect: https://docs.metamask.io/metamask-connect/

## Safety boundary

Vendor links are generated only for explicitly reviewed chain/network mappings.
Unknown EVM networks are not guessed from chain IDs because Trust Wallet UAI coin
identifiers are wallet-specific, not equivalent to EVM chain IDs.

Browser checkout treats vendor links as optional conveniences. It must validate
the expected wallet host/scheme before rendering a clickable action, never
auto-navigate, and remove all launch actions when a checkout is no longer payable.

These fixtures verify our interpretation of published contracts. They do not
replace physical-device acceptance testing across iOS/Android wallet versions.
