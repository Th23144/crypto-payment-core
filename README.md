# Crypto Payment Core

Crypto Payment Core is a compatibility-first extraction of an existing non-custodial crypto payment implementation into a standalone open-source payment infrastructure project.

The long-term goal is broader than any single commerce platform:

> Self-hosted, non-custodial, multi-chain crypto payment infrastructure with reusable verification, payment-state, webhook, and integration layers.

## Current baseline

The compatibility baseline is **Spatial Flow Crypto Pay Trial V0.3.0**. Its existing persistent WooCommerce contracts are intentionally preserved while reusable logic moves into Core.

The current implementation supports:

- WooCommerce payment-gateway integration.
- USDT on TRON/TRC20.
- Configured EVM native coins and ERC-20 assets.
- Configured Solana SOL and SPL assets.
- Configured Bitcoin/UTXO payments.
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

1. A completed M5 WooCommerce adapter whose real-chain payment/invoice creation and transaction settlement are Core-only through the common `PaymentApplicationService`, while V0.3.0 identifiers, tables, metadata, routes, and compatibility entrypoints remain stable.
2. An M4 headless self-hosted runtime with REST API, SQLite persistence, idempotency, signed webhooks, Docker packaging, and OpenAPI.

The headless runtime enables **TRON / USDT-TRC20 by default** and can register configured **EVM native/ERC-20, Solana native/SPL, and Bitcoin/UTXO** assets behind the same payment domain. It also supports opt-in partial/multi-transaction payments, expiry/late/overpayment policy, and non-custodial receiving-address inventory. It does not need WordPress or WooCommerce.

Run all local checks with:

```bash
./tools/test.sh
```

The GitHub release matrix is green. PHP 8.3 executes **129 behavioral tests with 0 failures**, including the real PDO SQLite persistence suite; the Core-only Woo architecture guard passes; PHP 8.1/8.3 Core/regression and Woo adapter syntax jobs pass; the production-shaped M4 Docker smoke stack passes; and the pinned WordPress 6.9.4 + WooCommerce 10.4.3 M5 compatibility matrix passes all nine migration scenarios.

### Headless development runtime

Copy `runtime/.env.example` to `runtime/.env`, set a strong API key, then run:

```bash
docker compose up --build
```

API contract: [`runtime/openapi.yaml`](runtime/openapi.yaml). Runtime details: [`runtime/README.md`](runtime/README.md). Multi-chain design/audit: [`docs/M6_MULTICHAIN_FOUNDATION.md`](docs/M6_MULTICHAIN_FOUNDATION.md).


### M4 Docker smoke gate

`docker-compose.smoke.yml` defines a production-shaped CI stack with:

- the real headless API image and SQLite database,
- a local TronGrid-compatible fixture service,
- a signed webhook receiver that intentionally fails the first deliveries,
- and a smoke runner that proves create → idempotent replay → transaction verification → settlement → persisted reload → webhook backoff → retry → recovery.

GitHub Actions runs this as the `m4-docker-smoke` release gate, and the gate is green.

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

The Woo package is still a development build, not yet a production replacement for an existing V0.3.0 installation. M5 is complete: real-chain execution is Core-only and duplicated legacy payment-domain execution has been removed. The adapter now requires **PHP 8.1+**. Production promotion still requires release hardening, upgrade-path review, and final live-network/security validation.

## Compatibility rule

Persistent V0.3.0 identifiers remain frozen until versioned migration support exists. This includes `SF_` symbols, database tables, WooCommerce gateway ID, WordPress option names, order metadata, and existing REST/AJAX contracts.

## Security

This is payment software. Do not deploy unreviewed development branches to production. Never place private keys or seed phrases in the project. See [`SECURITY.md`](SECURITY.md) and [`docs/SECURITY_MODEL.md`](docs/SECURITY_MODEL.md).

## License

Apache License 2.0. See [`LICENSE`](LICENSE).
