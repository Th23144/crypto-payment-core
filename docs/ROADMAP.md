# Roadmap

**2026-12-11:** This roadmap is retained as the historical development plan. Feature development is paused; unchecked items are not commitments to ship. The V0.1.0 Developer Preview source checkpoint and remaining gates are documented in [PROJECT_STATUS.md](../PROJECT_STATUS.md) and [DEVELOPER_PREVIEW.md](DEVELOPER_PREVIEW.md).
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

- [x] Produce a versioned/reproducible Woo development release artifact.
- [x] Normalize archive ordering, permissions and timestamps using source-derived `SOURCE_DATE_EPOCH`, embed deterministic commit/tree provenance, and emit an external SHA-256 sidecar.
- [x] Add a CI reproducibility gate that builds the Woo package twice, requires identical ZIP SHA-256 bytes, validates provenance/archive metadata, and uploads the verified artifact bundle.
- [ ] Validate one merchant-authorized positive live-network TRON/USDT payment through the Core-only WooCommerce release candidate on isolated staging (Issue #3).
  - [x] Observe a real confirmed mainnet USDT Transfer and re-query with Core/TronGrid; verify genuine chain proof, wrong receiver, insufficient amount and future-invoice replay. Read-only live network run #38047370903 passed.
  - [x] Fix malformed TronGrid event amounts being normalized into altered numbers and reject missing event timestamps; add automated regressions.
  - [x] Build guarded two-stage Woo staging acceptance that creates the actual invoice BEFORE a real transfer, then confirms the real hash and Woo paid state on the same persistent database; `tests/live/woo-tron-payment.php`.
  - [x] Create an operator-run isolated, durable Docker WordPress + MariaDB staging recipe with no published host ports. CI created a genuine waiting invoice, verified it survived container restart, and tested rejection of pre-invoice / post-expiration provider fixtures before state writes. Run #38062647854.
  - [x] Add a strict read-only `preflight` gate between invoice preparation and sending money: prove invoice/order/settings/receiver/amount are unchanged, ledger empty and >=15 minutes remain; stage CI requires it and exercises fail-closed sandbox drift. Do not confuse this with a genuine wallet ownership check or a completed transfer.
  - [ ] Deploy this recipe on a separate operator-controlled persistent Docker host; no permanent host has been connected or provisioned.
  - [ ] Authorize and send an intentionally small real transfer from an operator-controlled wallet and supply its public transaction hash; verify evidence and mark Issue #3 complete only after actual settlement. See `docs/TRON_MAINNET_LIVE_GATE.md`.
- [x] Verify the real V0.3.0 → current Core-powered Woo plugin upgrade in WordPress Playground without resetting the database (GitHub Actions #37946153616).
  - [x] Restore the exact original 61,253-byte historical ZIP and validate its archive SHA-256 plus all 15 extracted file hashes.
  - [x] Run unmodified original plugin services to create waiting, failed and paid historical invoices, then replace files with the new build.
  - [x] Check original settings, page/epoch, Woo orders, invoices, logs and unique transaction claims survive; verify idempotency, retries and fresh invoice creation.
  - [x] Add the separate upgrade workflow on every push and pull request, alongside the unchanged 7-job CI.
  - [x] Validate the **unmodified original V0.3.0** and the upgraded **Core-only Woo adapter** against real MySQL 8.0.46 and MariaDB 11.4.13. Separate PHP processes exercise advisory lock contention/timeouts, independent orders, reentrancy, exception release, SIGKILL cleanup, plus Core invoice and transaction-hash races. All 44 assertions passed across two databases (GitHub Actions #38037265669). See `docs/MYSQL_CONCURRENCY_GATE.md`.
- [ ] Complete a focused security review of replay protection, locking, persistence, webhooks, configuration, and adapter boundaries.
  - [x] Harden outbound HTTP and webhook redirect handling; bound hostile request IDs.
  - [x] Complete the next focused review pass and record concrete findings in GitHub Issue #1.
  - [x] Resolve Issue #1: canonical receiving-address identity, external-reference semantic conflict, network-aware inventory uniqueness, partial-transaction replay idempotency, and strict verified-amount parsing. Confirmed by the 7-job GitHub CI gate; 293 deterministic checks.
  - [ ] Continue review of remaining operational/configuration boundaries after Issue #1 is green.
- [ ] Run controlled live Bitcoin Core descriptor acceptance/recovery validation against a real watch-only source before production promotion.
- [ ] Complete physical-device wallet launch acceptance across representative iOS/Android wallet versions.
- [ ] Run controlled live-network acceptance for reviewed first-party market-data providers and verify operational rate-limit/failure behavior.

This stage is intentionally separate from M5: M5 proves architecture and compatibility; release hardening decides whether a build should be promoted for real deployment.

## M6 — Multi-chain payment platform — IN PROGRESS

### M6.0 — Multi-chain foundation

- [x] Add canonical chain-family and asset definitions.
- [x] Replace headless TRON-only validation with a configured asset registry.
- [x] Make transaction-reference canonicalization chain-family aware.
- [x] Snapshot asset identity so token contract/network configuration drift fails closed.
- [x] Add an authenticated `GET /v1/assets` discovery endpoint.
- [x] Keep transaction replay protection scoped by network-specific chain code + canonical transaction reference.

### M6.1 — EVM family

- [x] Add reusable ERC-20 JSON-RPC verification.
- [x] Validate RPC chain ID, receipt success, Transfer logs, contract, receiver, amount, invoice time, and confirmation policy.
- [x] Allow multiple configured EVM networks/assets without duplicating the payment domain.
- [x] Share EVM JSON-RPC/finality infrastructure across native and ERC-20 verification.
- [x] Make `asset` canonical in the Headless API while preserving the legacy `token` alias.
- [x] Add EVM native-asset transfers.
- [x] Add ordered provider failover without mixing provider views, shared block-confirmation policy, and block-hash reorg/inconsistency checks.
- [x] Add audited chain/token presets after contract provenance review.
- [x] Add the initial reviewed opt-in set: Ethereum ETH/USDC/USDT, Base ETH/USDC, and Arbitrum One ETH/USDC.
- [x] Lock chain/network/chain-ID/asset/kind/decimals/token-contract identity inside presets and reject identity overrides.
- [x] Keep RPC endpoint(s) and confirmation policy mandatory operator configuration rather than encoding provider/finality assumptions into presets.
- [x] Add authenticated preset discovery that exposes reviewed public identity/evidence without leaking runtime RPC configuration.
- [x] Reject unknown presets and duplicate custom+preset `chain + asset` definitions instead of silently selecting one.

### M6.2 — Solana family

- [x] Preserve case-sensitive Base58 transaction signatures end-to-end.
- [x] Add SOL native and SPL-token verification.
- [x] Add Solana genesis-hash network identity, confirmed/finalized policy, and ordered provider failover.

### M6.7 — Payment requests / checkout sessions

- [x] Add standards-aware Payment Request generation from live Payment state.
- [x] Add BIP-321-compatible Bitcoin mainnet payment URIs.
- [x] Add ERC-681 native/ERC-20 payment URIs with explicit EVM chain ID.
- [x] Add Solana Pay SOL/SPL transfer-request URIs.
- [x] Keep TRON conservative with address-only QR payload rather than inventing a wallet URI.
- [x] Refresh payment-request amount to the remaining balance after partial payments.
- [x] Add idempotent, persisted checkout sessions with high-entropy public capability tokens.
- [x] Add unauthenticated payer-facing checkout polling without exposing merchant references/secrets.
- [x] Cap checkout TTL by Payment expiry and disable QR/wallet payloads after terminal/expired state.
- [x] Redact public checkout capability tokens from access logs.
- [x] Add a first-party browser checkout UI and local QR renderer without third-party QR requests.
- [x] Add standards-driven wallet-launch UX only when Core supplies a `wallet_uri`; keep TRON address-only.
- [x] Add no-store/no-referrer/CSP browser hardening and redact browser capability paths from runtime access logs.
- [x] Add deterministic local-QR Node.js smoke plus production-shaped Docker browser-checkout coverage.
- [x] Add wallet-specific deep-link compatibility fixtures where standards differ in practice.
- [x] Keep canonical standards-based `wallet_uri` separate from reviewed vendor-specific `wallet_launches[]`.
- [x] Add fail-closed Trust Wallet mappings for reviewed Bitcoin/Ethereum/TRON mainnet assets and browser-side vendor URL sanitization.
- [x] Keep Phantom on standard Solana Pay and MetaMask on an explicit integration-required path rather than fabricating static payment URLs.
- [ ] Run a physical-device iOS/Android wallet acceptance matrix before production promotion.

### M6.6 — Quote / exchange-rate engine

- [x] Add exact decimal/integer fiat-to-crypto conversion with merchant-safe ceiling.
- [x] Add multi-provider median aggregation and configurable outlier rejection/quorum.
- [x] Add quote TTL and optional basis-point spread.
- [x] Persist quote/source snapshots and asset fingerprint for auditability.
- [x] Add idempotent quote creation and one-Payment quote consumption.
- [x] Allow Headless Payment creation from `quote_id` without caller-side crypto amount calculation.
- [x] Add fixed and generic HTTP-JSON provider adapters.
- [x] Add reviewed first-party adapters/presets for selected public market-data providers (Coinbase Exchange and Bitstamp).
- [x] Add stale/future-observation policy using provider-supplied market timestamps before quote aggregation.
- [x] Preserve exact decimal strings and fail closed if freshness rejection loses the configured source quorum.
- [x] Keep reviewed preset base URLs fixed so symbol mapping cannot become an arbitrary-URL/SSRF primitive.
- [ ] Run controlled live-network acceptance against the reviewed public providers before production promotion.

### M6.5 — Receiving-address management

- [x] Add merchant-provided public receiving-address inventory.
- [x] Atomically allocate an address when a Headless payment omits `receiver_address`.
- [x] Validate every inventory address through the selected chain-family codec.
- [x] Never automatically recycle an assigned address, preventing late-payment attribution ambiguity.
- [x] Keep private keys, seed phrases and signing outside the runtime.
- [x] Add optional HD/xpub/watch-only derivation as a separately reviewed non-custodial module.
- [x] Use a ranged public Bitcoin output descriptor instead of guessing a script/path from a raw xpub; delegate descriptor analysis/derivation to Bitcoin Core.
- [x] Reject common xprv/WIF private-key material locally before any RPC request and require Bitcoin Core `hasprivatekeys=false`, `isrange=true`, and `issolvable=true`.
- [x] Persist only descriptor fingerprint + non-hardened derivation cursor; never persist or return raw descriptor/xpub/RPC credentials.
- [x] Fail closed on provider-chain mismatch, wrong-network derived addresses, multipath descriptors, descriptor drift, and index exhaustion.
- [x] Use cross-process lock + compare-and-swap cursor semantics so addresses are committed before the cursor advances and concurrent derivation does not create silent gaps.
- [x] Keep watch-only derivation as authenticated administrative replenishment rather than adding provider RPC calls to the payment critical path.
- [x] Add inventory-low alerts and bulk import/export.
- [x] Add authenticated per-pool inventory summaries with available/assigned/retired counts and explicit low-stock state.
- [x] Add all-or-nothing validated bulk import for up to 1000 public addresses and a versioned audit export that never restores historical assigned/retired rows as available stock.
- [x] Add opt-in low/depleted operational webhook events with per-pool threshold overrides.
- [x] Bind inventory allocation to chain + asset + network so configuration/network drift fails closed.
- [x] Extend production-shaped Docker smoke to cover exhaustion, replenishment, summary and export.

### M6.4 — Payment lifecycle

- [x] Add opt-in multi-transaction partial-payment aggregation.
- [x] Claim every accepted transaction independently for replay protection.
- [x] Add explicit overpayment tracking while preserving legacy single-payment behavior by default.
- [x] Add invoice expiry and refresh-time expiration.
- [x] Detect/claim late on-chain funds and route them to an explicit late-payment state unless merchant policy allows settlement.
- [x] Add a background/CLI expiry sweeper for unattended headless invoices.
- [x] Add a minimum partial-payment/dust floor and merchant-configurable expiry grace window.

### M6.3 — Bitcoin family

- [x] Add Bitcoin transaction/output verification with satoshi-exact output aggregation.
- [x] Model UTXO confirmations, block-view consistency, address-network validation, and provider failover.
- [x] Define merchant receiving-address allocation as one-time public-address inventory; optional Bitcoin watch-only derivation is implemented as a separate descriptor-driven module rather than being embedded in verifier/payment-domain logic.

Each family must pass deterministic fixtures, provider-failure tests, replay
protection, finality tests, and an end-to-end headless API gate before release.

## M7 — Ecosystem

- PHP SDK.
- Node.js/TypeScript SDK.
- Python SDK.
- Next.js example.
- Additional commerce integrations where demand exists.
- Third-party adapter documentation and conformance tests.
