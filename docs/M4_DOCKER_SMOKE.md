# M4 Docker Smoke Gate

The M4 release gate is defined in `docker-compose.smoke.yml` and `.github/workflows/php-syntax.yml`.

It boots four services:

1. `mock-tron` — a deterministic TronGrid-compatible event endpoint.
2. `webhook-receiver` — validates HMAC signatures and intentionally fails the first two deliveries.
3. `payment-api` — the real runtime image with `pdo_sqlite` and persistent SQLite storage.
4. `smoke-runner` — exercises the public API and the real webhook worker entrypoint.

The runner proves:

- `/health` is available while `/v1/*` remains authenticated.
- payment creation succeeds and `Idempotency-Key` replay returns the same payment.
- transaction submission reaches the fixture provider over HTTP and settles the payment.
- a later HTTP request reloads the confirmed payment from SQLite.
- both initial outbox events survive intentional HTTP 500 responses and record retry state.
- retry scheduling can be made due again and the real `runtime/bin/dispatch-webhooks.php` worker recovers delivery.
- the receiver validates the documented `HMAC_SHA256(secret, timestamp + "." + raw_body)` signature on every attempt.

This smoke stack is intentionally separate from the normal development Compose file so no production or merchant credentials are required.
