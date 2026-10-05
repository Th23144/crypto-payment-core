# Headless Runtime

The runtime exposes the platform-neutral payment Core over a small self-hosted HTTP API.
It does not require WordPress or WooCommerce.

## Security defaults

- `/health` is public and contains no secrets.
- All `/v1/*` endpoints require `Authorization: Bearer <CPC_API_KEY>`.
- `POST /v1/payments` requires `Idempotency-Key`.
- SQLite runs in WAL mode with a 5-second busy timeout.
- Critical sections combine a cross-process file lock with a SQLite transaction.
- Webhook events are persisted in an outbox before delivery and are HMAC-SHA256 signed.

## Enabled assets

The runtime always registers the existing TRON / USDT-TRC20 adapter. Additional
EVM native coins and ERC-20 assets are configured through `CPC_EVM_ASSETS_JSON`.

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

TRON / USDT-TRC20 remains enabled by default. The M6 EVM family supports both configured native coins and ERC-20 assets through shared JSON-RPC/finality infrastructure; Ethereum, Arbitrum, Base and other EVM networks do not require duplicated payment-domain logic. Solana and Bitcoin remain separate upcoming chain families.
