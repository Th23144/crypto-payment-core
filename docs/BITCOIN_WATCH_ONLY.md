# Bitcoin watch-only receiving derivation

**Reviewed:** 2026-10-06

This module extends the merchant-provided receiving-address inventory without
introducing private-key custody. The runtime does not implement BIP32 elliptic
curve arithmetic. It uses Bitcoin Core output-descriptor utility RPCs as the
derivation engine and stores only public derived addresses plus a descriptor
fingerprint/cursor.

## Why descriptor-first instead of raw xpub-first

A raw extended public key does not, by itself, fully specify the output script
or the intended remaining derivation path. A Bitcoin output descriptor carries
that information explicitly. For a common BIP84 external receiving account an
operator can supply a ranged descriptor shaped like:

`wpkh([fingerprint/84h/0h/0h]xpub.../0/*)`

The runtime does not invent the account path or convert an arbitrary xpub into a
guessed script type.

BIP32 public child derivation is defined only for non-hardened child indexes.
BIP44/BIP84 place hardened derivation above the public external-chain/index
levels, which is why an account-level public descriptor can generate receive
addresses without a private key.

## Bitcoin Core contract

The configured derivation provider must support:

- `getblockchaininfo` — protects against deriving through a provider attached
  to the wrong configured Bitcoin chain.
- `getdescriptorinfo` — canonicalizes/analyzes the descriptor. The runtime
  requires `hasprivatekeys=false`, `isrange=true`, and `issolvable=true`.
- `deriveaddresses` — derives the requested ranged addresses.

Primary references:

- BIP32: https://github.com/bitcoin/bips/blob/master/bip-0032.mediawiki
- BIP44: https://github.com/bitcoin/bips/blob/master/bip-0044.mediawiki
- BIP84: https://github.com/bitcoin/bips/blob/master/bip-0084.mediawiki
- Bitcoin Core `getdescriptorinfo`: https://bitcoincore.org/en/doc/30.0.0/rpc/util/getdescriptorinfo/
- Bitcoin Core `deriveaddresses`: https://bitcoincore.org/en/doc/30.0.0/rpc/util/deriveaddresses/

## Secret and privacy boundary

The runtime must never receive a seed phrase, xprv, WIF private key, or other
signing material for this feature. Before any RPC request, the module performs a
conservative local preflight that rejects common extended-private-key prefixes
and WIF encodings. Bitcoin Core's `hasprivatekeys=false` result remains the
authoritative descriptor-level guard after that local no-network check.

A configured public descriptor/xpub is watch-only but still privacy-sensitive
because it can reveal a deterministic address set. Treat runtime configuration
containing it as private operational configuration.

The raw descriptor is not persisted to SQLite and is not returned by the HTTP
API. Persisted derivation state contains:

- chain
- asset
- network
- SHA-256 fingerprint of the canonical public descriptor
- next non-hardened derivation index
- timestamps

If the configured canonical descriptor changes after state initialization, the
runtime fails closed with `descriptor_changed`.

## Cursor and concurrency rules

A derivation request reads the current next index, derives outside the critical
database commit, then enters the existing cross-process lock/SQLite transaction.
The transaction checks that the cursor still equals the index used for
derivation, stores the address batch, and advances the cursor.

If another process won the race, the stale batch is discarded and derivation is
retried from the new cursor. The persisted cursor is not advanced before address
storage succeeds. This avoids deliberately burning ranges and creating recovery
gaps just because an RPC call or database write failed.

Indices are capped at the BIP32 non-hardened range. Multipath descriptors are
rejected by this initial module so one source has one unambiguous receive
sequence.

## Operational boundary

Derivation is an authenticated administrative replenishment action; it is not
performed automatically inside payment creation. Payments continue to consume
only already-materialized public addresses from the existing inventory. This
keeps Bitcoin Core utility-RPC availability outside the checkout critical path.

The existing inventory rules still apply:

- one-time assignment
- no automatic recycling
- exact chain + asset + network matching
- low/depleted inventory telemetry when configured
