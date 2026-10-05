# Open-source Readiness Checkpoint

Date: 2026-09-21

This repository is structured as a standalone open-source payment-infrastructure project, but it is **not yet declared production-ready**. M4 and M5 each still have environment/compatibility release gates that must run before production promotion.

## Completed at this checkpoint

- Spatial Flow Crypto Pay Trial V0.3.0 remains the compatibility/provenance baseline.
- Platform-neutral TRON/USDT verification Core exists without WordPress/WooCommerce runtime dependencies.
- Platform-neutral payment domain and `PaymentApplicationService` own create, verify, replay protection, and settlement-state behavior.
- Headless REST runtime exists with Bearer auth, idempotent payment creation, SQLite adapters, durable webhook outbox, HMAC signing, Docker packaging, health/readiness probes, structured logging, and OpenAPI.
- WooCommerce M5 adapter routes normal payment/invoice creation and real-chain transaction submission through the common Core application layer while preserving legacy V0.3.0 persistence/runtime identifiers.
- Core-started failures fail closed instead of replaying the legacy verifier path.
- 117 executable behavioral tests pass in the current environment with 0 failures.
- 7 additional PDO SQLite integration tests are present and wired into CI but cannot execute in the current PHP runtime because `pdo_sqlite` is unavailable.
- A production-shaped Docker smoke stack is wired into CI but cannot execute in the current ChatGPT environment because Docker is unavailable.
- Standalone WooCommerce bundled-Core build-resolution check passes.
- GitHub Actions CI, security policy, contribution policy, Apache-2.0 license, architecture decisions, roadmap, and migration policy are present.
- Sensitive-string review found no embedded merchant private key, seed phrase, production credential, or checked-in `.env`/key material. Public chain constants and synthetic test fixtures are expected and non-secret.

## Deliberately not done yet

- The M5 Woo development build has not been promoted as a production replacement for an existing V0.3.0 installation.
- The M5 adapter has not yet been exercised against a real WordPress + WooCommerce test installation with representative persisted V0.3.0 orders/rows.
- The legacy Woo execution path has not been deleted; it remains a compatibility fallback until that gate is green.
- M4 has not been labelled COMPLETE until the real PDO SQLite suite and Docker smoke job are observed passing in a capable environment.
- Persistent `SF_` symbols, WordPress options, database tables, gateway ID, metadata keys, and legacy routes have not been renamed.
- Ethereum, Arbitrum, Solana, and Bitcoin adapters have not been started.
- No private-key custody or wallet signing is implemented.
- The public repository/product brand is still a working name pending final naming/trademark/repository collision review.

## Next release gates

1. Run the M4 PDO SQLite suite and Docker smoke stack in a Docker/CI-capable environment.
2. Install the M5 development Woo package into a disposable WordPress + WooCommerce test environment and validate representative existing V0.3.0 orders, invoice rows, transaction rows, retries, and interrupted settlements.
3. Only after those gates are green, remove/deprecate duplicated legacy execution and consider the first public development release.
