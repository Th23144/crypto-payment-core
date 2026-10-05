# Crypto Payment Core

Crypto Payment Core is a compatibility-first extraction of an existing non-custodial crypto payment implementation into a standalone open-source payment infrastructure project.

The long-term goal is broader than any single commerce platform:

> Self-hosted, non-custodial, multi-chain crypto payment infrastructure with reusable verification, payment-state, webhook, and integration layers.

## Current baseline

The compatibility baseline is **Spatial Flow Crypto Pay Trial V0.3.0**. Its existing persistent WooCommerce contracts are intentionally preserved while reusable logic moves into Core.

The current implementation supports:

- WooCommerce payment-gateway integration.
- USDT on TRON/TRC20.
- Mainnet, Nile, and Shasta network configuration.
- Manual transaction-hash submission.
- TronGrid-backed transaction verification.
- Receiver, token-contract, amount, and transaction-time checks.
- Duplicate transaction protection.
- Invoice and transaction persistence.
- Order locking / concurrency protection.
- Customer-safe REST responses.
- Workspace authorization tokens and same-origin write protection.
- Admin-only sandbox settlement flow.
- Legacy payment-page compatibility plus the newer WooCommerce order-pay Workspace.

No private key, seed phrase, or wallet custody is part of the implementation.

## Repository layout

```text
crypto-payment-core/
├── core/                         # Platform-neutral verification/payment logic
├── integrations/
│   └── woocommerce/
│       └── spatial-flow-crypto-pay/  # Woo compatibility adapter
├── runtime/                      # Headless API, SQLite adapters, Docker, webhooks
├── tests/                        # Regression, Core, conformance, build tests
├── docs/                         # Architecture, security, provenance, roadmap
├── tools/
└── .github/workflows/
```

## Current architecture checkpoint

The project now has two independent surfaces built on the same platform-neutral Core:

1. An M5 WooCommerce adapter that routes payment/invoice creation and real-chain transaction settlement through the common `PaymentApplicationService` while preserving V0.3.0 identifiers, tables, metadata, and Woo-specific order behavior.
2. An M4 headless self-hosted runtime with REST API, SQLite persistence, idempotency, signed webhooks, Docker packaging, and OpenAPI.

The headless runtime currently enables **TRON / USDT-TRC20 only**. It does not need WordPress or WooCommerce.

Run all local checks with:

```bash
./tools/test.sh
```

In the current execution container, **119 executable behavioral tests pass with 0 failures**. This includes real local HTTP socket tests for the Tron provider and webhook failure/retry/HMAC path, plus six SQLite-engine/schema shadow checks. The additional 7 PHP PDO SQLite integration tests are present but skip locally because this PHP installation has no `pdo_sqlite`; CI is configured to load that extension and execute them. The standalone WooCommerce build-resolution check also passes. A real WordPress/WooCommerce compatibility bundle is also generated for CI; it seeds V0.3.0-style persisted rows into WordPress Playground and runs the M5 migration matrix.

### Headless development runtime

Copy `runtime/.env.example` to `runtime/.env`, set a strong API key, then run:

```bash
docker compose up --build
```

API contract: [`runtime/openapi.yaml`](runtime/openapi.yaml). Runtime details: [`runtime/README.md`](runtime/README.md).


### M4 Docker smoke gate

`docker-compose.smoke.yml` defines a production-shaped CI stack with:

- the real headless API image and SQLite database,
- a local TronGrid-compatible fixture service,
- a signed webhook receiver that intentionally fails the first deliveries,
- and a smoke runner that proves create → idempotent replay → transaction verification → settlement → persisted reload → webhook backoff → retry → recovery.

GitHub Actions runs this as the `m4-docker-smoke` release gate. The current ChatGPT execution container does not provide Docker, so this repository records that distinction instead of claiming the container test was executed here.

Build the standalone WooCommerce development package with:

```bash
./tools/build-woocommerce-plugin.sh
```

Build the disposable real WordPress/WooCommerce acceptance bundle with:

```bash
./tools/build-wordpress-acceptance-bundle.sh
```

Run that real compatibility gate on an environment with npm/network access using:

```bash
./tools/run-wordpress-acceptance.sh
```

The Woo package is still a migration/development build, not a production replacement for an existing V0.3.0 installation. M5 has made Core the primary application path for normal invoice creation and real-chain settlement, but the pinned real WordPress/WooCommerce Playground compatibility job still needs to be observed green before the legacy fallback is removed or the package is promoted for production use.

## Compatibility rule

Persistent V0.3.0 identifiers remain frozen until versioned migration support exists. This includes `SF_` symbols, database tables, WooCommerce gateway ID, WordPress option names, order metadata, and existing REST/AJAX contracts.

## Security

This is payment software. Do not deploy unreviewed development branches to production. Never place private keys or seed phrases in the project. See [`SECURITY.md`](SECURITY.md) and [`docs/SECURITY_MODEL.md`](docs/SECURITY_MODEL.md).

## License

Apache License 2.0. See [`LICENSE`](LICENSE).
