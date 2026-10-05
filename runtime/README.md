# Headless Runtime (M4)

The runtime exposes the platform-neutral payment Core over a small self-hosted HTTP API.
It does not require WordPress or WooCommerce.

## Security defaults

- `/health` is public and contains no secrets.
- All `/v1/*` endpoints require `Authorization: Bearer <CPC_API_KEY>`.
- `POST /v1/payments` requires `Idempotency-Key`.
- SQLite runs in WAL mode with a 5-second busy timeout.
- Critical sections combine a cross-process file lock with a SQLite transaction.
- Webhook events are persisted in an outbox before delivery and are HMAC-SHA256 signed.

## Endpoints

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
  "token": "USDT",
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

This M4 runtime currently supports TRON / USDT-TRC20 only. Multi-chain registration comes later through the existing `VerifierRegistry` boundary.
