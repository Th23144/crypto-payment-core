# Project Status

**Imported baseline:** Spatial Flow Crypto Pay Trial V0.3.0 behavior and persistence contracts.

**M0 — Standalone repository baseline:** COMPLETE.

**M1 — Regression harness:** COMPLETE.

**M2 — TRON verifier extraction:** COMPLETE.

**M3 — Payment domain extraction:** COMPLETE.

**M4 — Headless self-hosted runtime:** IMPLEMENTED / RC2 RELEASE GATE. The headless API, SQLite adapters, transactional locks, idempotency, durable outbox, signed webhooks, Docker packaging, liveness/readiness, access logging, OpenAPI contract, real-network contract tests, and a full Docker smoke stack are implemented. The current execution container still does not provide Docker or `pdo_sqlite`, so the final production-shaped SQLite/Docker gate is wired into CI but is not falsely reported as locally executed.

**M5 — WooCommerce adapter migration:** IMPLEMENTED / RC2 COMPATIBILITY GATE. Normal Woo invoice/payment creation and real-chain transaction submission now use the common Core application service when available. Woo retains only commerce-platform responsibilities and compatibility projection. Legacy execution remains as a pre-processing fallback while real WordPress/WooCommerce compatibility validation is still pending.

## Automated verification at this checkpoint

- 21 legacy V0.3.0 verifier regression tests.
- 11 WooCommerce payment-service/order-guard tests.
- 4 WooCommerce ↔ Core mapping tests, including V0.3.0 `tx_submitted` normalization.
- 4 WooCommerce ↔ Core application-adapter/create tests.
- 4 advisory-lock tests.
- 10 full Woo settlement/persistence tests, including Core fail-closed/no-legacy-replay and legacy `tx_submitted` recovery coverage.
- 16 platform-neutral chain/Core tests.
- 12 legacy/Core verifier conformance tests.
- 14 platform-neutral payment-domain tests.
- 14 headless HTTP/API contract tests.
- 3 real-network contract tests using local HTTP sockets (Tron provider + webhook failure/recovery/HMAC).
- 6 SQLite-engine/schema shadow tests using Python's native SQLite runtime.
- 7 PHP PDO SQLite persistence/transaction/outbox tests (execute when `pdo_sqlite` is available; CI is configured to provide it).
- 1 standalone WooCommerce build-resolution check.

**Local result in the current container: 119 executable behavioral tests PASS, 0 FAIL; PHP PDO SQLite suite SKIPPED because this PHP runtime exposes no PDO drivers; standalone Woo build check PASS.**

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

The WooCommerce integration still preserves the V0.3.0 persistent/runtime contracts existing installations depend on. In M5, Core owns the common create/verification/transaction-state path, while Woo owns commerce-specific order behavior, notes/meta, rate limits, `payment_complete()`, and compatibility persistence projection. The headless runtime remains additive and neither the M5 development Woo build nor the headless runtime replaces the production V0.3.0 installation at this checkpoint.

## M5 real Woo compatibility gate

- Added a disposable WordPress Playground bundle pinned to WordPress 6.9.4, PHP 8.3, and WooCommerce 10.4.3.
- The bundle installs the standalone M5 Woo build plus an acceptance harness into a real WordPress/WooCommerce runtime.
- The acceptance matrix seeds representative V0.3.0 rows and exercises waiting-payment reuse, verification-failed retry, transient `tx_submitted`, interrupted `paid_confirmed`, invoice-only duplicate references, manual review, cancelled replacement, network drift, and post-success idempotency.
- The current execution environment cannot download/run the Playground CLI, so this gate is wired into GitHub Actions as `m5-real-woo-playground` and is not falsely reported as locally executed.
- A compatibility defect found while building this matrix was fixed: legacy `tx_submitted` now hydrates as Core `waiting_payment`, preserving deterministic retry/rejection behavior.

## Release gate before calling M4 COMPLETE

1. Execute the 7 PHP PDO SQLite integration tests on a runtime with `pdo_sqlite` (CI is configured for this).
2. Run the new `m4-docker-smoke` CI job, which boots the production API image, real SQLite persistence, a local TronGrid fixture server, and a webhook receiver.
3. Require the Docker smoke runner to prove HTTP create/replay/settle/reload plus webhook failure, backoff state, HMAC verification, retry, and recovery.
4. Tag the resulting checkpoint as the first headless development release only after that CI gate is green.

## Next engineering work

1. Execute the pending M4 PDO SQLite + Docker smoke gates in a capable environment.
2. Observe the `m5-real-woo-playground` compatibility job passing against the pinned WordPress/WooCommerce matrix.
3. Only after that compatibility gate is green, begin deprecating/removing duplicated legacy payment-domain execution paths.
4. Do not start additional chains until the common runtime/adapter release gates are green.
