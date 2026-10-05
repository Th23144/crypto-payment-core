# Roadmap

The roadmap is deliberately staged. Multi-chain support is not a first milestone.

## M0 — Standalone repository baseline — COMPLETE

Goal: separate the project from the Spatial Flow application repository without changing runtime behavior.

- Import V0.3.0 as the WooCommerce compatibility baseline.
- Preserve all runtime identifiers and persistence keys.
- Add project documentation, contribution/security policy, CI syntax validation, and import manifest.
- Document current coupling and extraction boundaries.

Exit condition: repository can be developed independently and the imported plugin remains a reproducible baseline.

## M1 — Regression harness — COMPLETE

Goal: make refactoring safe.

- [x] Add tests for address codec/normalization.
- [x] Add tests for token amount integer arithmetic.
- [x] Add fixture-based tests for valid/invalid TRC20 transfers.
- [x] Cover wrong receiver, wrong contract, underpayment, old transaction, failed transaction, duplicate transaction, provider failure, and already-paid reconciliation.
- [x] Cover settlement idempotency and order-lock semantics.
- [x] Capture the accepted V0.3.0 verification/settlement response codes and state transitions as compatibility fixtures for the current extraction boundary.

Exit condition: core verification and settlement behavior can be changed internally without relying on manual regression testing.

## M2 — TRON verifier extraction — COMPLETE

Goal: create the first platform-neutral chain boundary.

- [x] Move TRON address/codec and integer helpers into the platform-neutral Core.
- [x] Introduce a `ChainVerifier` contract.
- [x] Add a TRON/TronGrid verifier behind an HTTP-client port.
- [x] Add legacy/Core conformance tests for the first verification slice.
- [x] Add the WordPress HTTP adapter and compatibility facade.
- [x] Switch the WooCommerce verifier path after settlement-level regression gates are complete, retaining an explicit legacy rollback path.
- [ ] Normalize broader provider responses into chain-neutral transaction objects as the payment domain is extracted.

Exit condition: TRON transaction verification can be tested without WordPress or WooCommerce bootstrapped.

## M3 — Payment domain extraction — COMPLETE

Goal: make invoice/payment state independent of WooCommerce.

- [x] Define Payment, Invoice, Transaction, TokenAmount, and VerificationResult models.
- [x] Define persistence, transaction-claim, lock, clock, event, and verifier-registry ports.
- [x] Move reusable transition rules into the application/domain layer; verification-result disposition and settlement state are Core-owned.
- [x] Map WooCommerce order/invoice state through a compatibility adapter while preserving all existing persistence identifiers.

Exit condition: a payment can be created, verified, and settled in tests using in-memory adapters only. **MET.**

## M4 — Headless self-hosted runtime — COMPLETE

Goal: Crypto Payment Core can operate without WordPress.

- [x] Add an HTTP API around the application layer.
- [x] Add SQLite persistence adapters for payments and transaction claims.
- [x] Add mandatory idempotency keys for payment creation.
- [x] Add durable outbox events and HMAC-SHA256 webhook signing.
- [x] Add cross-process locks combined with SQLite transactions.
- [x] Add Docker-based self-hosting and a webhook worker.
- [x] Add health/readiness endpoints and structured access logging.
- [x] Add an OpenAPI 3.1 contract.
- [x] Keep TRON/USDT as the only enabled asset in the M4 API.
- [x] Add real-network socket tests for the provider and signed webhook failure/retry/recovery path.
- [x] Add SQLite-engine/schema shadow verification independent of PHP PDO.
- [x] Add a production-shaped Docker smoke stack and GitHub Actions release gate.
- [x] Observe the PHP PDO SQLite suite and Docker smoke job passing in GitHub Actions.

Exit condition: an external application can create and complete a TRON/USDT payment without WooCommerce. **MET**, including the real SQLite/Docker release gate.

## M5 — WooCommerce adapter migration — COMPLETE

Goal: the WooCommerce plugin becomes a consumer of the common Core rather than the owner of it.

- [x] Route normal invoice/payment creation through `PaymentApplicationService::create()`.
- [x] Route real-chain transaction verification, replay protection, and invoice state transitions through `PaymentApplicationService::submit()`.
- [x] Preserve migration compatibility for existing orders, gateway/options, metadata, invoice/transaction tables, and compatibility symbols.
- [x] Keep Woo-specific order eligibility, rate limiting, notes/meta, sandbox behavior, and `payment_complete()` in the adapter.
- [x] Fail closed to manual review if Core starts processing and then fails; do not replay the legacy verifier/settlement path.
- [x] Add adapter/create and settlement regression tests proving Core is the active path.
- [x] Build a pinned WordPress Playground compatibility harness with representative V0.3.0 persisted orders/rows and wire it into CI.
- [x] Observe the real WordPress 6.9.4 + WooCommerce 10.4.3 Playground compatibility job passing.
- [x] Remove duplicated legacy verifier, invoice-creation, and real-chain settlement execution while retaining V0.3.0 persistence/facade compatibility.

Exit condition: normal Woo payment creation and real-chain settlement are Core-driven, a real WooCommerce compatibility environment proves existing V0.3.0 persisted contracts remain usable, and duplicated legacy payment-domain execution is removed. **MET.**

## Pre-M6 — Release hardening

Before widening the asset surface:

- [ ] Produce a versioned/reproducible Woo development release artifact.
- [ ] Validate one positive live-network TRON/USDT payment through the Core-only release candidate.
- [ ] Review upgrade behavior from an existing V0.3.0 installation.
- [ ] Complete a focused security review of replay protection, locking, persistence, webhooks, configuration, and adapter boundaries.

This stage is intentionally separate from M5: M5 proves architecture and compatibility; release hardening decides whether a build should be promoted for real deployment.

## M6 — Additional chains

Add chains one at a time, with the same normalized verifier contract.

Suggested sequence:

1. Ethereum / stablecoins.
2. Arbitrum / stablecoins.
3. Solana / stablecoins.
4. Bitcoin.

Each chain requires fixtures, replay protection, finality policy, token/asset identity rules, provider abstraction, and failure-mode tests before release.

## M7 — Ecosystem

- PHP SDK.
- Node.js/TypeScript SDK.
- Python SDK.
- Next.js example.
- Additional commerce integrations where demand exists.
- Third-party adapter documentation and conformance tests.
