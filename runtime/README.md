# Headless Runtime

**Development snapshot:** Do not use this runtime to handle real merchant funds or expose its development configuration to the public internet. The fixture-only demo in the [root README](../README.md) is the recommended evaluation path. The preview includes fenced concurrent Webhook leases and recovery; consumers must still implement at-least-once delivery deduplication. See [project status](../PROJECT_STATUS.md).
The runtime exposes the platform-neutral payment Core over a small self-hosted HTTP API.
It does not require WordPress or WooCommerce.

## Security defaults

- `/health` is public and contains no secrets.
- All `/v1/*` endpoints require `Authorization: Bearer <CPC_API_KEY>`.
- `POST /v1/payments` requires `Idempotency-Key`. A repeated external_reference with different amount/asset/receiver/quote/policy fails with `409 external_reference_conflict`, even if a new idempotency key is supplied. Exact semantic replays remain permitted.
- SQLite runs in WAL mode with a 5-second busy timeout.
- Critical sections combine a cross-process file lock with a SQLite transaction.
- Webhook events are persisted in an outbox before delivery and are HMAC-SHA256 signed.

## Enabled assets

The runtime always registers the existing TRON / USDT-TRC20 adapter. Additional EVM native/ERC-20 assets use `CPC_EVM_ASSETS_JSON`; Solana native/SPL assets use `CPC_SOLANA_ASSETS_JSON`; Bitcoin/UTXO assets use `CPC_BITCOIN_ASSETS_JSON`.

A chain code identifies a concrete network. Use distinct values such as
`ETHEREUM`, `ARBITRUM`, and `BASE`; transaction replay protection is scoped
by `chain + transaction reference`.

Example:

```json
[
  {
    "chain": "ETHEREUM",
    "network": "mainnet",
    "asset": "USDT",
    "kind": "token",
    "decimals": 6,
    "contract": "0x...",
    "rpc_urls": ["https://rpc-a.example", "https://rpc-b.example"],
    "chain_id": 1,
    "confirmations": 12
  },
  {
    "chain": "ETHEREUM",
    "network": "mainnet",
    "asset": "ETH",
    "kind": "native",
    "decimals": 18,
    "rpc_urls": ["https://rpc-a.example", "https://rpc-b.example"],
    "chain_id": 1,
    "confirmations": 12
  }
]
```

`rpc_urls` is ordered. A verification attempt stays on one provider for its complete chain view; only provider/not-found/finality/reorg-view failures may retry the next provider. Deterministic payment failures (wrong receiver, wrong asset, underpayment, failed transaction) never switch providers. The legacy single `rpc_url` field remains accepted. Provider URLs are private runtime configuration and are never returned by the asset API.

### Reviewed EVM identity presets

`CPC_EVM_PRESETS_JSON` provides an opt-in catalog for a deliberately small set
of reviewed EVM asset identities. A preset fixes the chain code, network, chain
ID, native/token kind, decimals, and token contract where applicable. It cannot
be used to override those identity fields.

Each preset activation must still provide:

- exactly one of `rpc_url` or `rpc_urls`;
- an explicit `confirmations` value.

The runtime does not treat a preset as a finality recommendation. In particular,
an L2 block-confirmation count is an operator policy and must not be confused
with economic finality on the underlying settlement chain.

Current reviewed preset IDs:

- `ethereum-eth`
- `ethereum-usdc`
- `ethereum-usdt`
- `base-eth`
- `base-usdc`
- `arbitrum-eth`
- `arbitrum-usdc`

Example:

```json
[
  {
    "preset": "ethereum-usdc",
    "rpc_urls": ["https://eth-rpc-a.example", "https://eth-rpc-b.example"],
    "confirmations": 12
  },
  {
    "preset": "base-eth",
    "rpc_url": "https://base-rpc.example",
    "confirmations": 5
  }
]
```

Custom `CPC_EVM_ASSETS_JSON` definitions remain supported and can be used
alongside presets, but a duplicate `chain + asset` definition fails closed.
`GET /v1/evm-presets` exposes only the reviewed public identity/evidence
catalog; it never echoes configured RPC URLs or confirmation values.

See `docs/EVM_PRESETS.md` for the evidence and trust boundary.

### Solana configuration

Solana entries require an expected `genesis_hash` so a provider connected to the
wrong cluster cannot settle a payment. `commitment` is `confirmed` or
`finalized`; payments should normally use `finalized`.

```json
[
  {
    "chain": "SOLANA",
    "network": "mainnet-beta",
    "asset": "SOL",
    "kind": "native",
    "decimals": 9,
    "rpc_urls": ["https://sol-rpc-a.example", "https://sol-rpc-b.example"],
    "genesis_hash": "<base58 genesis hash>",
    "commitment": "finalized"
  },
  {
    "chain": "SOLANA",
    "network": "mainnet-beta",
    "asset": "USDC",
    "kind": "token",
    "decimals": 6,
    "mint": "<base58 mint>",
    "rpc_url": "https://sol-rpc.example",
    "genesis_hash": "<base58 genesis hash>",
    "commitment": "finalized"
  }
]
```

Solana signatures are Base58 and case-sensitive. The runtime preserves the exact
signature bytes/string; it never lowercases them.

### Bitcoin configuration

Bitcoin uses native UTXO outputs rather than account/token events. The verifier
aggregates every standard output paying the invoice address and compares the
total in satoshis. It checks RPC chain identity, block hash/main-chain view,
confirmation policy and invoice time before settlement.

```json
[
  {
    "chain": "BITCOIN",
    "network": "mainnet",
    "asset": "BTC",
    "kind": "native",
    "decimals": 8,
    "providers": [
      {"url": "http://bitcoin:8332", "username": "rpcuser", "password": "rpcpass"}
    ],
    "rpc_chain": "main",
    "confirmations": 2
  }
]
```

Provider credentials remain private runtime configuration. Mainnet/testnet/signet/
regtest address prefixes are checked locally before an invoice is created.

## Endpoints

### `GET /v1/assets`

Returns the enabled chain/asset catalog (family, network, decimals, protocol and
public token contract/mint identifier). It does not expose provider credentials.


### `GET /health`

Returns service/version health only.

### `POST /v1/payments`

Headers:

```text
Authorization: Bearer <api-key>
Idempotency-Key: merchant-order-1001-attempt-1
Content-Type: application/json
```

Body:

```json
{
  "external_reference": "order_1001",
  "chain": "TRON",
  "asset": "USDT",
  "token_decimals": 6,
  "expected_amount_raw": "12500000",
  "receiver_address": "T...",
  "fiat_currency": "USD",
  "fiat_amount": "12.50"
}
```

### `GET /v1/payments/{payment_id}`

Returns the current payment/invoice state.

### `POST /v1/payments/{payment_id}/transactions`

```json
{"transaction_hash":"<TRON tx hash>"}
```

The network call occurs outside the payment critical section. Settlement, transaction claiming, payment persistence, and outbox event persistence happen inside the settlement transaction.

## Webhooks

Set both `CPC_WEBHOOK_URL` and `CPC_WEBHOOK_SECRET`. The worker sends an envelope:

```json
{"id":"42","event":"payment.confirmed","data":{},"occurred_at":"..."}
```

Headers include:

```text
X-CryptoPay-Timestamp: <unix-seconds>
X-CryptoPay-Signature: v1=<hex hmac sha256>
```

Verify `HMAC_SHA256(secret, timestamp + "." + raw_body)` and reject stale timestamps.
Failed deliveries use exponential backoff capped at one hour.

## Docker

Copy `runtime/.env.example` to `runtime/.env`, generate a strong API key (for example `openssl rand -hex 32`), set `CPC_API_KEY`, then:

```bash
docker compose up --build
```

TRON / USDT-TRC20 remains enabled by default. M6 now includes EVM native/ERC-20, Solana native/SPL, and Bitcoin/UTXO chain families behind the same payment domain.


## Lifecycle worker

The Docker stack includes an `expiry-worker` that evaluates invoice deadlines
every 30 seconds. The one-shot equivalent is:

```bash
php runtime/bin/expire-payments.php 500
```

Lifecycle policy is opt-in per payment. `min_partial_amount_raw` rejects dust-like
partial transactions while still allowing a smaller final remainder.
`grace_period_seconds` extends the effective payment deadline without changing
the nominal `expires_at`. After the effective deadline, normal expiry/late-payment
rules apply.


## Receiving-address inventory

The runtime can allocate merchant-provided **public receiving addresses** without
holding private keys. Register addresses with `POST /v1/receiving-addresses`.
When `POST /v1/payments` omits `receiver_address`, the runtime atomically
assigns the oldest available address for that exact `chain + asset`.

Assigned addresses are intentionally **one-time inventory** and are not
automatically returned to the pool after payment, expiry, or cancellation.
This prevents late on-chain funds from becoming ambiguous after address reuse.
Merchants that intentionally reuse a single account address can continue passing
`receiver_address` directly.

The address API accepts only public addresses; seed phrases, private keys and
signing material are outside the receive/verify architecture.

### Inventory operations and low-stock alerts

Operational inventory endpoints are authenticated:

- `GET /v1/receiving-addresses/summary` groups existing pools by
  chain/asset/network and returns available, assigned, retired, total,
  low-threshold and low-state fields.
- `POST /v1/receiving-addresses/bulk` validates the entire request first, then
  imports 1–1000 public addresses. Existing addresses are reported rather than
  duplicated.
- `GET /v1/receiving-addresses/export` returns a versioned audit snapshot with
  assignment/retirement metadata. It is intentionally **not** a direct import
  format: bulk import creates only available stock and never restores an
  historical assigned address as available. The HTTP export is capped at 5000
  rows and reports `exported_count`, `total_count`, and `truncated` so a
  large inventory cannot be mistaken for a complete snapshot.

Low-stock webhook events are opt-in. `CPC_RECEIVING_ADDRESS_LOW_THRESHOLD=0`
(the default) disables them. A positive default threshold can be overridden per
pool with `CPC_RECEIVING_ADDRESS_LOW_THRESHOLDS_JSON`, keyed by
`CHAIN:ASSET`.

Address allocation matches `chain + asset + network`. Inventory registered for
an older/different network is never silently consumed after configuration drift.

The storage identity is `chain + asset + network + canonical address`. Public
receivers are normalized before direct Payment creation, single registration,
bulk import and duplicate detection: EVM address casing and TRON 41-hex/
Base58Check representations cannot bypass the one-time inventory guarantee.
Solana addresses remain case-sensitive, and Bitcoin address validation remains
network-aware.

Existing SQLite receiving-address tables are rebuilt transactionally to include
the network in their uniqueness constraint. IDs, assigned/retired status,
payment bindings and audit timestamps are preserved. On first startup for each
active asset identity, historical address rows are canonicalized. If multiple
historical rows represent the same on-chain receiver, startup fails closed with
an explicit manual-remediation error. Do not erase, merge or recycle previously
assigned addresses merely to bypass this check; reconcile the historical
payment records before resuming acceptance.

When an inventory-backed Payment reserves an address, the runtime can emit:

- `receiving_address.inventory_low` when the remaining available count reaches
  the configured positive threshold.
- `receiving_address.inventory_depleted` when the remaining available count
  reaches zero.

These are operational telemetry events delivered through the existing durable
webhook outbox when publication is available. Alert publication is deliberately
non-blocking: an outbox/telemetry failure cannot turn an already-reserved address
into a failed payment request. The authenticated summary endpoint remains the
authoritative pollable inventory state.

### Optional Bitcoin watch-only descriptor replenishment

Bitcoin inventory can optionally be replenished from a privately configured
**ranged public output descriptor**. This module does not implement secp256k1 or
BIP32 arithmetic itself and does not accept a seed/private key. It delegates
descriptor analysis and address derivation to a configured Bitcoin Core RPC
endpoint:

1. A local no-network preflight rejects common xprv/WIF private-key encodings.
2. `getblockchaininfo` must match the asset's configured `rpc_chain`.
3. `getdescriptorinfo` must report `hasprivatekeys=false`,
   `isrange=true`, and `issolvable=true`.
4. Multipath descriptors are rejected in this first implementation.
5. `deriveaddresses` generates only the requested non-hardened index range.
6. Every returned address is revalidated locally against the configured Bitcoin
   address network before entering inventory.

Enable it by adding `receiving_descriptor` to the relevant
`CPC_BITCOIN_ASSETS_JSON` row. An optional `derivation_provider` can point at
a trusted Bitcoin Core RPC endpoint when the normal verification provider does
not expose utility RPC methods. If omitted, the first Bitcoin provider is used.

The descriptor/xpub remains runtime configuration. SQLite stores only a SHA-256
descriptor fingerprint and the next derivation index. Neither the descriptor nor
RPC credentials are returned by the derivation-status API.

Use:

- `GET /v1/receiving-addresses/derivation-sources` to inspect configured
  source type and persisted cursor without revealing descriptor material.
- `POST /v1/receiving-addresses/derive` with `chain`, `asset`, and an
  optional `count` (1–100, default 20) to derive the next batch into inventory.

The cursor uses compare-and-swap semantics. Network derivation occurs before the
critical database commit; if another process advances the cursor first, the
losing process retries from the new index. The cursor advances only after the
derived addresses are successfully stored, avoiding silent address-index gaps.
Changing the canonical descriptor after a cursor is initialized fails closed
instead of starting a second sequence under the same chain/asset/network.

This is watch-only receive infrastructure, not a wallet. It never signs,
constructs spending transactions, imports private keys, or turns the runtime
into a custodian. See `docs/BITCOIN_WATCH_ONLY.md` for the reviewed security
boundary.


## Locked exchange-rate quotes

`POST /v1/quotes` converts a fiat amount into an exact chain raw amount before a
payment exists. Quote arithmetic is decimal/integer only: no binary floating
point is used, and the required crypto amount is rounded upward to the smallest
chain unit.

The engine queries all configured providers, takes a median, removes observations
outside `CPC_QUOTE_MAX_DEVIATION_BPS`, then requires the configured source quorum.
A quote snapshots its asset fingerprint, price, raw amount, source observations,
spread and expiry. A Payment can reference `quote_id` and omit
`expected_amount_raw`, `fiat_currency` and `fiat_amount`.

A quote can bind to only one Payment. Quote expiry and later asset-contract/network
configuration drift both fail closed. Direct raw-amount Payment creation remains
available for integrations that calculate their own prices.

Four provider types are currently runtime-configurable:

- `fixed`: deterministic rates keyed by `ASSET/FIAT` or `CHAIN:ASSET/FIAT`.
- `http_json`: GET a configured URL template and read a dot-path JSON string/integer.
- `coinbase_exchange`: first-party adapter for Coinbase Exchange's public product ticker.
- `bitstamp`: first-party adapter for Bitstamp's public market ticker.

The Coinbase Exchange and Bitstamp adapters use their provider-supplied ticker
timestamps rather than treating HTTP receipt time as market-observation time.
Each supports `max_age_seconds` (default 120) and
`max_future_skew_seconds` (default 30). Stale or implausibly future
observations are rejected before median/outlier aggregation; if the remaining
providers cannot satisfy `CPC_QUOTE_MIN_SOURCES`, quote creation fails closed.

Both reviewed adapters require the published price field to remain an exact JSON
string/integer. They do not route exchange prices through PHP binary floating
point. Optional `pair_map` entries can override a default exchange symbol using
either `ASSET/FIAT` or the more specific `CHAIN:ASSET/FIAT` key.

Example:

```json
[
  {
    "id": "coinbase",
    "type": "coinbase_exchange",
    "max_age_seconds": 120,
    "max_future_skew_seconds": 30
  },
  {
    "id": "bitstamp",
    "type": "bitstamp",
    "max_age_seconds": 120,
    "max_future_skew_seconds": 30
  }
]
```

Provider rejection diagnostics distinguish `stale_observation`,
`future_observation`, `invalid_response`, `unsupported_pair`, and
`provider_http_error` from generic provider failures. See
`docs/MARKET_DATA_PROVIDERS.md` for the reviewed source contract.

HTTP provider secrets belong only in private runtime environment configuration.


## Payment requests and checkout sessions

`GET /v1/payments/{payment_id}/payment-request` derives the current payable
amount directly from Payment state. For partial payments the generated request
uses the remaining balance rather than the original invoice total.

Wallet URI behavior is intentionally standards-aware:

- Bitcoin mainnet: BIP-321-compatible `bitcoin:` URI.
- EVM native/ERC-20: ERC-681 URI when a configured EVM `chain_id` is available.
- Solana SOL/SPL: Solana Pay transfer-request URI.
- TRON: address-only QR payload. The runtime does not invent a non-standard
  amount-bearing TRON URI.

`wallet_launches` is a separate, optional list of reviewed wallet-vendor launch
links. It never replaces `wallet_uri` or changes the QR payload. Current reviewed
vendor coverage is deliberately narrow: Trust Wallet on Bitcoin mainnet,
Ethereum mainnet (native/ERC-20), and TRON mainnet (native/TRC-20). Unsupported
chain/network mappings fail closed instead of guessing a wallet-specific asset
identifier.

For TRON, the canonical request remains `address_only`; a Trust Wallet vendor
launch may still be present as an explicit convenience. Internal `41...` TRON
addresses are converted through Core's existing address codec to a wallet-facing
Base58Check address for that vendor link only.

`POST /v1/checkout-sessions` wraps an existing Payment in a short-lived
payer-facing session. The merchant receives a high-entropy `public_token` and
relative `public_path`. `GET /public/checkout-sessions/{public_token}` is
intentionally unauthenticated so a checkout page can poll it, but it does not
expose merchant external references, quote-provider details, API credentials,
or the token itself.

Checkout expiry is capped by the underlying Payment's effective expiry. Once the
session expires or the Payment reaches a terminal/non-payable state, wallet URI
and QR payload fields become null. Public checkout capability tokens are redacted
from HTTP access logs.


## First-party browser checkout

A created Checkout Session can now be opened directly at
`GET /checkout/{public_token}`. The route is a capability URL: possession of the
unguessable token grants read-only access to payer-facing payment information.

The browser surface is intentionally self-contained:

- HTML, CSS, JavaScript and the QR encoder are served from the same runtime.
- QR codes are generated locally in the browser from the exact
  `payment_request.qr_payload`; addresses and wallet URIs are never sent to a
  third-party QR API.
- The page polls only the same-origin
  `/public/checkout-sessions/{public_token}` endpoint with caching disabled.
- Amount, asset, network, recipient, countdown and remaining balance are rendered
  from the public Checkout Session view.
- Standard wallet launch links appear only when Core emitted a `wallet_uri`.
  TRON therefore remains address-only; the UI does not invent a non-standard
  TRON payment URI.
- Reviewed vendor launches are rendered separately. The browser currently
  accepts only the exact Trust Wallet HTTPS send-route shape produced by Core,
  validates host/scheme/path/query fields before rendering it, and never
  auto-navigates to a wallet vendor.
- Phantom continues to use the standard Solana Pay request. The project does not
  fabricate a stateless Phantom payment URL because Phantom's own transaction
  deeplink flow is session/encryption based.
- The project does not emit a guessed MetaMask payment deep link; current
  MetaMask mobile/cross-platform guidance is connector-based.
- Capability paths are redacted in runtime access logs, and the browser response
  uses `no-store`, `no-referrer`, clickjacking protection and a restrictive
  Content Security Policy.

The browser page is **not** an on-chain address scanner. It reflects the Payment
state already known by the runtime. Integrations still submit transaction
references through the existing verification flow; automatic chain discovery is
a separate future capability and is not implied by this UI.


Detailed reviewed wallet mappings and evidence are recorded in
`docs/WALLET_COMPATIBILITY.md`. CI validates the published-contract fixtures and
browser URL sanitizer, but those checks are not a substitute for physical-device
acceptance testing across wallet app versions and operating systems.
