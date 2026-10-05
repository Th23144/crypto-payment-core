# Project Status

**Imported baseline:** Spatial Flow Crypto Pay Trial V0.3.0 behavior and persistence contracts.

**M0 — Standalone repository baseline:** COMPLETE.

**M1 — Regression harness:** COMPLETE.

**M2 — TRON verifier extraction:** COMPLETE.

**M3 — Payment domain extraction:** COMPLETE.

**M4 — Headless self-hosted runtime:** COMPLETE. The headless API, SQLite adapters, transactional locks, idempotency, durable outbox, signed webhooks, Docker packaging, liveness/readiness, access logging, OpenAPI contract, real-network contract tests, PHP PDO SQLite integration suite, and full Docker smoke stack have all passed the GitHub release gate.

**M5 — WooCommerce adapter migration:** COMPLETE. Real-chain invoice creation, verification, replay protection, payment-state transitions, and settlement authority are Core-only. V0.3.0 tables/meta/routes and compatibility function symbols remain, but duplicated legacy verifier/invoice/settlement execution has been removed. The pinned WordPress 6.9.4 + WooCommerce 10.4.3 migration matrix remains green after removal.

## Automated verification at this checkpoint

- 21 Woo compatibility-facade verifier regression tests.
- 11 WooCommerce payment-service/order-guard tests.
- 4 WooCommerce ↔ Core mapping tests, including V0.3.0 `tx_submitted` normalization.
- 4 WooCommerce ↔ Core application-adapter/create tests.
- 7 advisory-lock tests, including same-request re-entrancy and portable SQLite/WordPress option-lock fallback.
- 10 full Woo settlement/persistence tests, including Core fail-closed/no-legacy-replay and legacy `tx_submitted` recovery coverage.
- 16 platform-neutral chain/Core tests.
- 12 Woo-facade/Core verifier conformance tests.
- 14 platform-neutral payment-domain tests.
- 14 headless HTTP/API contract tests.
- 3 real-network contract tests using local HTTP sockets (Tron provider + webhook failure/recovery/HMAC).
- 6 SQLite-engine/schema shadow tests using Python's native SQLite runtime.
- 7 PHP PDO SQLite persistence/transaction/outbox tests (execute when `pdo_sqlite` is available; CI is configured to provide it).
- 1 standalone WooCommerce build-resolution check.

**CI release-gate result:** PHP 8.3 executes 129 behavioral tests with 0 failures (including the 7 PDO SQLite integration tests), the Core-only Woo architecture guard passes, standalone Woo build verification passes, the production-shaped M4 Docker smoke gate passes, and the 9-scenario real WordPress/WooCommerce M5 compatibility matrix passes. Woo adapter syntax gates and Core/regression gates are green on PHP 8.1 and 8.3.

## M4 runtime now includes

- `POST /v1/payments` with mandatory `Idempotency-Key`.
- `GET /v1/payments/{payment_id}`.
- `POST /v1/payments/{payment_id}/transactions`.
- Public `/health` and `/ready` probes.
- Bearer API-key authentication for `/v1/*`.
- M4 asset gate: TRON / USDT-TRC20 only.
- SQLite/WAL persistence for payments, transactions, idempotency keys, and webhook outbox.
- Cross-process file locks combined with SQLite transactions.
- Network/provider verification remains outside payment critical sections.
- Payment + transaction claim + outbox writes are transactionally grouped inside the settlement critical section.
- HMAC-SHA256 signed webhooks with durable retries and exponential backoff.
- Docker Compose service + webhook worker.
- Structured JSON request logging without request bodies or credentials.
- OpenAPI 3.1 contract.

## Compatibility boundary

The WooCommerce integration preserves the V0.3.0 persistent/runtime contracts existing installations depend on. Core now exclusively owns real-chain create/verification/transaction-state behavior; Woo owns commerce-specific order behavior, notes/meta, rate limits, `payment_complete()`, Sandbox simulation, and compatibility persistence projection. The development Woo package now requires PHP 8.1+. M5 completion is an architectural milestone, not a declaration that the package is production-ready.

## M5 real Woo compatibility gate

- Added a disposable WordPress Playground bundle pinned to WordPress 6.9.4, PHP 8.3, and WooCommerce 10.4.3.
- The bundle installs the standalone M5 Woo build plus an acceptance harness into a real WordPress/WooCommerce runtime.
- The acceptance matrix seeds representative V0.3.0 rows and exercises waiting-payment reuse, verification-failed retry, transient `tx_submitted`, interrupted `paid_confirmed`, invoice-only duplicate references, manual review, cancelled replacement, network drift, and post-success idempotency.
- GitHub Actions successfully executes the pinned Playground compatibility job; all nine V0.3.0 migration scenarios pass.
- The compatibility run also validated the portable order-lock fallback used when a WordPress database layer does not expose MySQL `GET_LOCK()`.
- A compatibility defect found while building this matrix was fixed: legacy `tx_submitted` now hydrates as Core `waiting_payment`, preserving deterministic retry/rejection behavior.

## Release gates completed

- PHP PDO SQLite persistence/transaction/outbox suite: PASS.
- M4 production-shaped Docker / HTTP / SQLite / webhook smoke: PASS.
- M5 pinned WordPress 6.9.4 + WooCommerce 10.4.3 compatibility matrix: PASS.
- Woo adapter syntax compatibility on PHP 8.1 and 8.3: PASS.
- Core/regression suite on PHP 8.1 and 8.3: PASS.

## Next engineering work

1. Perform release hardening on the Core-only Woo adapter: versioning, reproducible release artifact, upgrade-path review, and a final live-network positive-path validation.
2. Run a focused security review of payment-state transitions, replay protection, webhook signing, secrets/configuration, and the Woo compatibility boundary.
3. Create the first versioned private/development release only after those release checks pass.
4. Begin M6 chain expansion after the single-chain release candidate is stable.