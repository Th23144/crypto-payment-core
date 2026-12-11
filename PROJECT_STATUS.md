# Project Status

## V0.1.0 Developer Preview source checkpoint — 2026-12-11

Feature development is paused. The scoped preview incorporates independently verified SQLite and Webhook hardening without enabling or merging experimental automatic settlement.

- Tested executable source: [e989e43](https://github.com/Th23144/crypto-payment-core/commit/e989e43436dbd90aa993c36c79121a253667f1a5). Ten jobs passed across the three workflows below.
- [PHP CI: seven jobs](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130402) — PHP 8.1/8.3 regressions, M4 Docker smoke, WordPress/WooCommerce compatibility, syntax and reproducible development artifact.
- [MySQL/MariaDB concurrency: two jobs](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130362) — verified legacy and Core plugin activation, real independent process locks/races, and no-funds staging preparation.
- [V0.3.0 real upgrade: one job](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130361) — historical plugin/database compatibility.
- The separate broader candidate [c9a8d42](https://github.com/Th23144/crypto-payment-core/commit/c9a8d42d226c6ba874d4e56e3a262bcd05278834) also has successful historical CI from 2026-11-26, including the real PHP lease and migration regressions. That does not authorize merging the automatic-settlement stack.
- Earlier December main and first preview MySQL/MariaDB runs failed during legacy plugin initialization/activation; the corrected isolated harness explicitly uses WordPress's activation API, verifies the archived files, checks a fresh bootstrap, and passed both database jobs. No race assertion was removed.
- [PR #21](https://github.com/Th23144/crypto-payment-core/pull/21) remains open/draft, and [Issue #20](https://github.com/Th23144/crypto-payment-core/issues/20) remains the broader integration gate.
- No production deployment, real transfer, comprehensive security certification, active-user claim, or tagged GitHub Release is part of this checkpoint.

See [Developer Preview acceptance record](docs/DEVELOPER_PREVIEW.md) for precise scope, evidence and unresolved risks. Earlier milestone labels and counts below are retained as historical records, not current production approval.

## Historical engineering record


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
- 23 platform-neutral payment-domain tests, including settled partial-payment replay and malformed verified-amount fail-closed behavior.
- 14 EVM chain-family tests.
- 7 reviewed EVM preset identity/configuration tests covering canonical contracts/decimals, identity override rejection, explicit RPC/finality policy, registry integration, and duplicate custom+preset rejection.
- 9 Solana chain-family tests.
- 9 Bitcoin/UTXO chain-family tests.
- 10 Bitcoin watch-only output-descriptor derivation tests, including local private-key preflight, provider chain identity, network validation, cursor persistence, and descriptor-drift rejection.
- 6 quote/exchange-rate engine tests.
- 10 first-party market-data provider/freshness tests.
- 8 standards-aware Payment Request URI tests.
- 9 reviewed wallet deep-link compatibility fixture tests.
- 54 headless HTTP/API contract tests, including receiving-address bulk import, inventory summary/export, network-scoped low/depleted alert behavior, watch-only derivation API boundaries, EVM preset discovery/privacy, and network-drift rejection.
- 2 Node.js browser-checkout smokes: local QR encoding across TRON/Bitcoin/EVM/Solana plus wallet-launch URL sanitization.
- 5 real-network contract tests using local HTTP sockets, including provider/webhook redirect refusal, Tron verification and webhook HMAC/retry/recovery.
- 6 Headless security-hardening tests for outbound HTTP URLs/headers, request-ID safety and webhook configuration.
- 9 SQLite-engine/schema shadow tests using Python's native SQLite runtime, including the watch-only derivation cursor table.
- 29 PHP PDO SQLite persistence/transaction/outbox/quote/checkout/inventory/derivation-cursor tests (execute when `pdo_sqlite` is available; CI is configured to provide it).
- 1 standalone WooCommerce build-resolution check.

**CI release-gate result:** the release gate executes 293 deterministic behavioral checks with 0 failures: 284 PHP checks plus 9 Python SQLite-engine/schema shadow checks. Coverage includes Woo compatibility, Core/domain, EVM, Solana, Bitcoin, Bitcoin watch-only descriptor derivation, quote/market-data providers, Payment Request, reviewed wallet compatibility, Headless API, receiving-address inventory, network contracts, and PDO SQLite persistence. Separate Node.js gates verify local QR encoding and browser wallet-launch sanitization. The Core-only Woo architecture guard passes, standalone Woo build verification passes, the production-shaped Docker smoke gate passes, and the 9-scenario real WordPress/WooCommerce compatibility matrix passes. Woo adapter syntax gates and Core/regression gates are green on PHP 8.1 and 8.3. A seventh CI job now proves the Woo development ZIP is reproducible by building it twice, requiring identical SHA-256 bytes, validating deterministic ZIP metadata and embedded provenance, then uploading ZIP/checksum/provenance together.

The focused payment-identity hardening verified in GitHub Issue #1 is completed: canonical receiver identity across EVM/TRON/Bitcoin/Solana, immutable external-reference payment terms across differing idempotency keys, network-scoped address uniqueness, preservation of legacy address assignment during SQLite table rebuild/normalization, fail-closed historical duplicate detection, idempotent replay of earlier settled partial transactions, and strict verified-amount parsing. The overall Pre-M6 security review remains **IN PROGRESS**.

## M4 runtime now includes

- `POST /v1/payments` with mandatory `Idempotency-Key`.
- `GET /v1/payments/{payment_id}`.
- `POST /v1/payments/{payment_id}/transactions`.
- Public `/health` and `/ready` probes.
- Bearer API-key authentication for `/v1/*`.
- M6 asset model: TRON/TRC-20, EVM native/ERC-20, Solana native/SPL, and Bitcoin/UTXO families now share the same payment domain. TRON/USDT remains the default built-in asset; additional families are explicit runtime configuration.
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
- Reproducible Woo development artifact: PASS. CI builds the package twice byte-for-byte, verifies embedded source commit/tree/epoch provenance and SHA-256, and uploads the verified ZIP/checksum/provenance as a commit-scoped artifact.

## M6 — Multi-chain payment platform

**IN PROGRESS.**

Completed engineering layers:

- EVM native and ERC-20 verification with chain-ID checks, confirmation policy, provider failover, and inconsistent/reorg view rejection.
- Reviewed opt-in EVM identity presets for Ethereum ETH/USDC/USDT, Base ETH/USDC, and Arbitrum One ETH/USDC. Presets lock chain ID, network, asset kind, decimals, and canonical token contract, while RPC endpoints and confirmation policy remain mandatory operator configuration.
- Preset identity fields cannot be overridden, unknown presets fail closed, duplicate custom+preset chain/asset definitions are rejected, and authenticated `GET /v1/evm-presets` exposes only reviewed public metadata/evidence—not private RPC configuration.
- Solana SOL and SPL verification with case-sensitive Base58 signatures, genesis-hash cluster identity, commitment/finality policy, and provider failover.
- Bitcoin/UTXO verification with network-aware address validation, satoshi-exact output aggregation, chain identity, confirmations, and provider failover.
- Chain-aware transaction-reference canonicalization.
- Asset identity snapshots that fail closed if network/token configuration changes after invoice creation.
- Optional multi-transaction partial payments, overpayment tracking, expiry, late-payment handling, minimum-partial/dust floor, and grace windows.
- Background/CLI expiry sweeping.
- Non-custodial merchant receiving-address inventory with atomic one-time assignment and no automatic address recycling.
- Receiving addresses are canonicalized by chain family before registration, direct-payment persistence, bulk deduplication and request hashing. SQLite identity is chain + asset + network + canonical address; old inventory tables are migrated without changing assignment/retirement status.
- Historical same-network canonical address collisions cause a fail-closed bootstrap error requiring operator reconciliation; assigned address history is never silently merged or made available again.
- A reused external_reference with changed payment terms returns 409 external_reference_conflict rather than silently referencing an older invoice.
- Authenticated inventory summary, bulk import (1–1000 validated public addresses), and versioned audit export with explicit truncation metadata.
- Optional per-pool low-stock thresholds with `receiving_address.inventory_low` and `receiving_address.inventory_depleted` operational webhook events; alerts are disabled by default until a positive threshold is configured.
- Receiving-address allocation and inventory counts are bound to `chain + asset + network`, so inventory from an older/different network cannot suppress low-stock telemetry or be consumed after configuration drift.
- Optional Bitcoin watch-only replenishment uses privately configured ranged output descriptors and Bitcoin Core `getdescriptorinfo` / `deriveaddresses`; the runtime does not implement secp256k1/BIP32 private-key derivation itself.
- Watch-only derivation performs a local no-network xprv/WIF preflight, then requires Bitcoin Core to report `hasprivatekeys=false`, `isrange=true`, and `issolvable=true`; wrong-chain providers, multipath descriptors, wrong-network addresses, descriptor drift, and hardened-index exhaustion fail closed.
- SQLite persists only a canonical descriptor SHA-256 fingerprint plus the next non-hardened index. Raw descriptor/xpub material and RPC credentials remain private runtime configuration and are never returned by the derivation-status API.
- Derivation uses compare-and-swap cursor updates under the existing cross-process lock/SQLite transaction: addresses are stored before the cursor advances, and concurrent stale batches retry from the winning cursor rather than silently burning ranges.
- Derivation is an authenticated administrative replenishment action, not part of payment creation. Checkout consumes only already-materialized public addresses from the one-time inventory.
- Real Docker smoke coverage for address allocation, exhaustion, bulk replenishment, inventory summary/export, and cross-process expiry.
- Cross-user-safe runtime advisory lock files for API/worker cooperation.
- Exact fiat-to-crypto quote engine using decimal/integer arithmetic only.
- Multi-provider median aggregation, outlier filtering, quorum, TTL, spread, and source snapshots.
- SQLite-persisted idempotent quotes that can be consumed by exactly one Payment.
- Quote-backed Payment creation that removes caller-side crypto amount calculation.
- Fixed and generic HTTP-JSON rate-provider adapters.
- Reviewed first-party Coinbase Exchange and Bitstamp public ticker adapters with fixed official endpoint hosts, exact string-price handling, configurable pair maps, and deterministic fixtures based on their published API contracts.
- Provider timestamp freshness policy using Coinbase's documented date-time `time` and Bitstamp's documented Unix `timestamp`; stale observations and implausibly future observations are rejected before median/outlier aggregation.
- Structured rate-provider rejection diagnostics distinguish stale/future observations, invalid responses, unsupported pairs, and provider HTTP errors; lost freshness quorum fails quote creation closed.
- First-party provider presets keep base URLs non-configurable, so pair mapping cannot turn a reviewed preset into an arbitrary-URL/SSRF primitive.
- Standards-aware Payment Requests: BIP-321-compatible Bitcoin, ERC-681 EVM, Solana Pay, and conservative TRON address-only fallback.
- Dynamic remaining-balance QR payloads for partial-payment flows.
- SQLite-backed idempotent Checkout Sessions with high-entropy public capability tokens.
- Public payer polling that automatically disables QR/wallet payloads after session/payment expiry or settlement.
- Access-log redaction for public checkout capability tokens.
- First-party browser checkout at `/checkout/{public_token}` with same-origin polling, responsive payer-facing state, copy actions, countdown, network/token warnings, and standards-driven wallet launch when Core supplies a `wallet_uri`.
- Local browser QR rendering from the exact Core `qr_payload`; no address or payment URI is sent to a third-party QR service.
- Browser capability hardening with `no-store`, `no-referrer`, clickjacking protection, restrictive CSP, and access-log redaction for both browser and JSON capability paths.
- Deterministic Node.js QR smoke plus production-shaped Docker coverage for the browser route and local assets.
- Reviewed wallet-launch compatibility is separated from canonical payment URIs through `wallet_launches[]`: Trust Wallet mainnet links are generated only for explicitly reviewed Bitcoin, Ethereum native/ERC-20, and TRON native/TRC-20 mappings.
- TRON remains canonically `address_only`; Trust Wallet vendor launches normalize internal `41...` addresses through the existing Core codec to wallet-facing Base58Check without changing the QR payload contract.
- Phantom stays on the standard Solana Pay `solana:` request path; no stateless Phantom-only payment URL is fabricated.
- MetaMask has no guessed static payment deep link; current mobile/cross-platform behavior remains an explicit future connector integration.
- Browser checkout validates both standard wallet URI schemes and vendor launch host/path/query shape before rendering clickable links, and removes vendor launches once a checkout is non-payable.
- Wallet compatibility fixtures are backed by reviewed official documentation and CI, but are not a substitute for physical iOS/Android wallet acceptance testing.

The browser checkout reflects Payment state already known to the runtime. It does **not** add automatic on-chain address discovery/watching; transaction discovery is a separate future capability and must not be inferred from the UI.

## Next engineering work

1. Continue the focused security and operational-boundary review; the historical V0.3.0 real upgrade and real MySQL 8 / MariaDB 11 multi-process order-lock and duplicate-transaction gates have both passed.
2. Run the remaining external acceptance gates: positive live-network TRON/Core-only payment, physical-device wallet launch matrix, controlled Coinbase Exchange/Bitstamp validation, and live Bitcoin descriptor recovery validation.
3. Define release signing/tagging policy separately from reproducible packaging before any production promotion.
4. Expand EVM presets only when new chain/token identities have equivalent first-party provenance; do not bulk-import community token lists.

## Real V0.3.0 upgrade gate — PASS (2026-10-09)

- The exact user-supplied 61,253-byte V0.3.0 ZIP is pinned, archive-hash
  verified, and all 15 plugin file hashes match the original manifest.
- True WordPress 6.9.4 / WooCommerce 10.4.3 Playground in-place upgrade test:
  actual V0.3.0 plugin creates options, workspace page/epoch, three Woo orders,
  waiting/failed/paid invoices, ledger claim and logs; current reproducible
  Core-powered plugin replaces files **on the same database** and passes
  preservation, retry, idempotency and fresh-invoice assertions.
- Successful first historical-upgrade acceptance:
  https://github.com/Th23144/crypto-payment-core/actions/runs/37946153616
- The separate upgrade workflow runs on all pushes and pull requests, alongside
  existing seven jobs.
- Scope: deterministic provider fixture, SQLite Playground, in-process shim for
  legacy-only MySQL advisory-lock calls. **Not** a live-funds verification,
  production MySQL concurrency test or mobile-wallet device acceptance.

## Real MySQL/MariaDB concurrency gate — PASS (2026-10-10)

- New GitHub Actions job matrix: MySQL 8.0.46 and MariaDB 11.4.13;
  pinned WordPress 6.9.4, WooCommerce 10.4.3 and PHP 8.3.
- Installs the verified untouched historical V0.3.0 archive, runs actual
  MySQL advisory locks from independent PHP connections, then updates plugin
  files on the same database and tests the new Core-powered adapter.
- Checks competing same-order locks, server-side timeout, distinct-order
  concurrency, nested reentrancy, release on callback exception, lock ownership,
  and server cleanup after a SIGKILL'd PHP worker.
- New Core payment-path checks race three separate PHP processes to create
  one invoice and two processes to claim the same transaction hash for two
  distinct Woo orders. Precisely one invoice is created; one transaction claim
  and one paid order are accepted. The database uniqueness index is checked.
- **44 assertions passed**: 22 for each database, composed of 9 original-plugin
  and 13 upgraded-plugin assertions each. Initial successful matrix:
  https://github.com/Th23144/crypto-payment-core/actions/runs/38037265669
- Triggered on all pushes and pull requests, distinct from the real upgrade
  gate and existing PHP CI suite. Technical contract:
  `docs/MYSQL_CONCURRENCY_GATE.md`.
- Limits: deterministic mocked TronGrid network responses; one ephemeral
  WordPress installation per matrix lane; controlled concurrency rather than
  indefinite soak testing. This does not prove live-chain settlement or all
  production infrastructure/failover conditions.

## TRON mainnet acceptance — read-only PASS; merchant receipt PENDING (2026-10-10)

- **Read-only LIVE TronGrid verification passed**:
  https://github.com/Th23144/crypto-payment-core/actions/runs/38047370903
  Real confirmed TRC20 USDT Transfer identified via the official TronGrid
  endpoint, then validated by the production Core verifier. Wrong receiver,
  excessive expected amount, and historical replay all correctly reject.
  The negative test calls reuse the exact successful live response bytes to
  avoid provider rate-limit noise; no simulated positive chain evidence.
- Security fix: reject malformed raw TRC20 event values and missing/nonpositive
  block timestamps instead of silently sanitizing/accepting them. Regression
  tests added and part of regular PHP CI.
- A **staging-only guarded two-phase WooCommerce test tool** is committed at
  `tests/live/woo-tron-payment.php`: prepare actual order/invoice and timestamp
  on a staging database, then verify a merchant-authorized new mainnet transfer
  hash and complete the original Woo order. It never signs or sends funds.
  See `docs/TRON_MAINNET_LIVE_GATE.md`.
- **NOT COMPLETE:** no merchant-initiated new USDT transfer to the prepared
  invoice has been supplied or settled. Public historical TRON transactions
  cannot be presented as proof of that end-to-end gate. Issue #3 remains open.

## Dedicated persistent TRON staging — deployment verified in ephemeral CI (2026-10-10)

- Built dedicated internal-only WordPress 6.9.4 / WooCommerce 10.4.3 /
  PHP 8.3 and MariaDB 11.4 staging Compose stack, with named filesystem
  and database volumes and generated local credentials (ignored by Git).
- `tools/tron-staging.sh` provides bounded operator commands for init,
  prepare, **read-only pre-send preflight**, settle, status, and non-destructive stop.
  The pre-send gate checks the stored order/invoice binding, amount, original
  timestamps, receiver, live gateway configuration, empty transaction ledger
  and >=15 minutes of remaining invoice validity. It cannot prove control of
  a merchant wallet and does not submit funds.
- Real Docker smoke created a Core-powered awaiting-payment invoice, fully
  stopped and restarted containers and confirmed the exact Woo invoice,
  order and unpaid state survived.
- Hardened `tests/live/woo-tron-payment.php`: Core read-only on-chain
  preflight now requires block inclusion no earlier than the original invoice
  creation and no later than the original expiry **before** calling the
  mutating Core/Woo settlement service.
- Negative-only mocked provider cases at -60 seconds and +2 hours both
  rejected before any Woo or transaction-ledger mutation.
- CI proof: https://github.com/Th23144/crypto-payment-core/actions/runs/38062647854
- **Still pending:** operate that tested Compose recipe on a genuinely
  persistent, operator-owned external host, create a real invoice, authorize
  and send a genuine merchant-owned small TRON USDT transfer, then verify
  order settlement with its real tx hash. GitHub hosted CI is ephemeral.
- Issue #3 remains open; never send funds to the CI dummy receiving address.
