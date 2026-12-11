# Changelog

## V0.1.0 Developer Preview — source checkpoint (2026-12-11)

- Reserve the SQLite writer before protected reads and preserve tracked transaction rollback on migration failure.
- Add atomic Webhook leases, ownership fencing, crash recovery, concurrent outbox migration and stale retry-snapshot protection.
- Require PHP PDO SQLite and Node.js in the full regression runner; add four persistent concurrency/migration regression suites.
- Exclude local runtime data and sensitive configuration from the runtime Docker build context and Git tracking defaults.
- Verify the immutable historical Woo fixture and use actual WordPress plugin activation plus fresh-process bootstrap checks in the MySQL/MariaDB acceptance harness.
- All ten automated acceptance jobs passed on `e989e43`. See [the evidence and scope](docs/DEVELOPER_PREVIEW.md).
- Experimental automatic settlement remains outside this preview. This is not a production release or guarantee of security or ongoing maintenance.

## M6 — Multi-chain platform in progress

- Closed Pre-M6 security findings from Issue #1: Core payment settlement now treats an earlier accepted partial transaction as an idempotent replay even after a later transaction completes the invoice, without extra provider I/O. Verified amount_raw must be a positive unsigned integer and never has non-digits stripped.
- Headless payment creation enforces immutable external_reference payment semantics across different Idempotency-Key values. Changed amount, asset, receiver, quote or policy returns 409 external_reference_conflict; identical requests can replay.
- Added canonical receiver normalization for TRON (41-hex/Base58Check), EVM (lowercase hex), Solana (case-sensitive Base58) and network-aware Bitcoin addresses before storing, importing and hashing payment requests.
- Updated receiving-address SQLite uniqueness to chain + asset + network + canonical address. Existing databases migrate in-place without deleting address IDs, assignment, retirement or timestamps.
- Added a one-time-per-active-asset historical canonicalization pass; any pre-existing duplicate canonical receiver is rejected without merging or resetting historical states.
- Added 11 behavioral regressions in Core/Headless/PDO SQLite. Final security-fix CI is 7/7 success, with 293 deterministic checks (284 PHP + 9 Python shadow checks).
- This does not close the larger Pre-M6 security or actual V0.3.0 to current WordPress upgrade gates.

- Added a reviewed, opt-in EVM preset catalog for Ethereum ETH/USDC/USDT, Base ETH/USDC, and Arbitrum One ETH/USDC.
- Presets lock reviewed chain ID, network, native/token kind, decimals and canonical token contract; runtime configuration cannot override those identity fields.
- Preset activation still requires explicit operator-supplied RPC endpoint(s) and a positive confirmation policy, avoiding false equivalence between L1/L2 block counts and economic finality.
- Added authenticated `GET /v1/evm-presets` public-metadata discovery without echoing private RPC URLs or runtime confirmation settings.
- Added deterministic preset tests for canonical identities, override rejection, missing RPC/confirmation policy, unknown presets, verifier/asset-registry integration, and custom+preset duplicate rejection.
- Initial preset evidence is recorded in `docs/EVM_PRESETS.md` from Ethereum/Base/Arbitrum chain documentation plus Circle/Tether/verified token sources. Community token lists are not accepted as sufficient provenance for catalog entry.

- Replaced the ad-hoc Woo `zip -qr` development packaging path with a deterministic ZIP builder using stable path ordering, normalized permissions/timestamps, fixed compression settings, and source-derived `SOURCE_DATE_EPOCH`.
- Added embedded `BUILD-PROVENANCE.json` plus external provenance/ SHA-256 sidecars recording deterministic plugin identity, source commit, source tree and source epoch without wall-clock/runner/path noise.
- Added dirty-source refusal for Core/Woo packaging paths unless an explicit local-only override is supplied.
- Added a dedicated GitHub Actions reproducibility gate that builds the Woo package twice in independent directories, requires identical byte-level SHA-256 output, validates archive/provenance invariants, and uploads the verified ZIP/checksum/provenance bundle.
- The first verified CI artifact for this gate produced Woo ZIP SHA-256 `4e40ee3ae06fc4a73e9a862eb0ee32a22fc9bd2432136168ffc07b446b314a62`; packaging reproducibility does not imply production release readiness.

- Added standards-aware Payment Request generation with BIP-321-compatible Bitcoin mainnet URIs, ERC-681 EVM native/ERC-20 URIs, Solana Pay SOL/SPL URIs, and a conservative address-only TRON fallback.
- Added persisted idempotent Checkout Sessions with high-entropy public capability tokens and payer-facing unauthenticated polling.
- Public checkout views hide merchant external references and internal payment identifiers, cap session expiry by Payment expiry, and disable wallet/QR payloads after terminal state.
- Added access-log redaction for checkout capability tokens.
- Added a first-party browser checkout at `/checkout/{public_token}` with same-origin state polling, remaining-amount display, countdown, copy actions, network/token warnings, and standards-driven wallet launch.
- Added local browser QR generation from the exact Core `qr_payload`; payer addresses/payment URIs are not sent to a third-party QR service, and TRON remains conservative address-only.
- Added browser capability hardening with no-store/no-referrer, clickjacking protection, restrictive CSP, and log redaction for the browser capability path.
- Added Node.js QR encoding smoke for representative TRON, Bitcoin, EVM, and Solana payloads plus Docker smoke for the browser route/local assets.
- Browser checkout polling reflects Payment state already known to the runtime; this milestone does not claim automatic on-chain address discovery/watching.
- Added a separate `wallet_launches[]` compatibility layer so wallet-vendor links never replace or redefine canonical BIP-321/ERC-681/Solana Pay/TRON address-only payment requests.
- Added reviewed Trust Wallet launch generation for Bitcoin mainnet, Ethereum mainnet native/ERC-20, and TRON mainnet native/TRC-20 using documented Universal Asset IDs; unreviewed chain/network mappings fail closed.
- TRON Trust Wallet links reuse Core's existing address codec to convert internal `41...` hex receivers to wallet-facing Base58Check while preserving the canonical address-only QR contract.
- Added explicit compatibility policy for Phantom (standard Solana Pay; no fabricated stateless vendor URL) and MetaMask (connector integration required; no guessed static payment URL).
- Added browser-side validation of standard wallet URI schemes and Trust Wallet HTTPS host/path/query shape before rendering clickable launch actions.
- Added nine PHP wallet-compatibility fixtures plus a Node.js malicious-URL rejection smoke; production-shaped Docker smoke verifies Trust Wallet TRON launch behavior and removal after settlement.
- Wallet compatibility is documentation-contract/CI validated only at this stage; physical iOS/Android wallet acceptance remains a release-hardening requirement.

- Added exact fiat-to-crypto quote arithmetic, multi-source median/outlier filtering, TTL/spread snapshots, SQLite quote persistence, idempotent quote creation, and single-Payment quote consumption.
- Added fixed and generic HTTP-JSON rate-provider adapters; JSON floating prices are deliberately rejected by the generic adapter to avoid silent binary-float precision loss.
- Added reviewed first-party Coinbase Exchange and Bitstamp public ticker adapters with fixed official endpoint hosts and optional chain-aware `pair_map` symbol overrides.
- Coinbase Exchange preserves the documented string `price` and RFC3339 `time`; Bitstamp preserves the documented string `last` and Unix-second `timestamp`.
- Added provider timestamp freshness enforcement with configurable maximum age/future skew. Stale or implausibly future observations are excluded before aggregation and can cause quote creation to fail closed if quorum is lost.
- Added structured provider rejection reasons for stale/future observations, invalid responses, unsupported pairs, and provider HTTP errors.
- Added ten deterministic first-party provider tests covering exact-decimal handling, official URL construction, pair mapping, freshness rejection, diagnostics, and Coinbase+Bitstamp quorum.
- First-party market-data presets are contract/fixture validated; controlled live-network exchange acceptance remains a release-hardening task.
- Added `quote_id` provenance to Payment/Invoice snapshots and Headless Payment creation.
- Rebuilt the Headless OpenAPI document after detecting malformed duplicated YAML from an earlier incremental patch.

- Added chain-family/asset registry abstractions and chain-aware transaction-reference canonicalization.
- Added EVM native and ERC-20 verification with ordered provider failover, chain-ID checks, confirmation policy, and block-hash view consistency.
- Added Solana SOL and SPL verification with exact Base58 signature preservation, genesis-hash cluster checks, commitment/finality policy, and provider failover.
- Added Bitcoin/UTXO verification with network-aware Base58Check/SegWit validation, satoshi-exact output aggregation, RPC-chain checks, confirmations, and provider failover.
- Added asset-identity snapshots so contract/network drift after invoice creation fails closed.
- Added optional partial/multi-transaction aggregation, overpayment tracking, expiry, late-payment handling, minimum-partial/dust floors, and expiry grace periods.
- Added a background/CLI expiry worker and Docker service.
- Added merchant-provided public receiving-address inventory with atomic one-time allocation; assigned addresses are not automatically recycled.
- Added authenticated receiving-address inventory summary, validated bulk import, and versioned audit export. Bulk import creates only available public stock and cannot restore historical assigned/retired state.
- Added opt-in default/per-pool low-stock thresholds plus `receiving_address.inventory_low` and `receiving_address.inventory_depleted` operational events; alert publication never blocks payment creation after a successful address reservation.
- Tightened inventory allocation to `chain + asset + network`, preventing an address registered for an older/different network from being consumed after configuration drift.
- Added strict receiving-address threshold configuration parsing and explicit export `exported_count` / `total_count` / `truncated` metadata.
- Extended deterministic API/SQLite coverage and production-shaped Docker smoke through inventory exhaustion, bulk replenishment, summary, export, and network-drift rejection.
- Added optional Bitcoin watch-only receiving-address replenishment using ranged public output descriptors and Bitcoin Core `getdescriptorinfo` / `deriveaddresses`, avoiding a hand-rolled secp256k1/BIP32 implementation in the payment runtime.
- Added a local no-network private-key preflight for common xprv/WIF encodings, followed by Bitcoin Core `hasprivatekeys=false` enforcement; seeds/private keys/signing remain outside the runtime.
- Added provider-chain identity checks, local derived-address network validation, multipath rejection, non-hardened index bounds, descriptor-fingerprint drift protection, and authenticated derivation-source/replenishment API endpoints that never reveal raw descriptor/xpub material.
- Added SQLite watch-only cursor persistence with descriptor fingerprint + next index only, and compare-and-swap advancement under the existing cross-process lock so address storage precedes cursor movement.
- Kept derivation outside payment creation: operators replenish public inventory administratively, while checkout continues consuming only already-materialized one-time addresses.
- Tightened inventory counts as well as allocation to exact `chain + asset + network`, preventing stale-network stock from masking active-network low-stock alerts.
- Added ten deterministic descriptor-derivation tests, four additional Headless API checks, four PDO SQLite cursor checks, and a SQLite schema-shadow check.
- Added Docker smoke coverage for address allocation and unattended expiry.
- Hardened file/SQLite locking so CLI workers and API processes running as different OS users do not poison each other's advisory locks.
- M6 remains an engineering milestone, not a claim of live-network or production readiness across all supported chain families.

## M5 complete — Core-only WooCommerce runtime

- Removed the Woo real-chain fallback to the V0.3.0 verifier and settlement engine; `PaymentApplicationService` is now the only real-chain payment authority.
- Removed the duplicated legacy invoice-creation branch; Woo invoice creation now requires the Core application adapter.
- Reduced Sandbox to an isolated WooCommerce administrator simulation path so it no longer carries the old real-chain settlement engine.
- Replaced the production V0.3.0 TRON verifier/address/integer helper implementations with thin compatibility wrappers over platform-neutral Core classes.
- Preserved V0.3.0 tables, order metadata, gateway/options, routes, migration handling, and compatibility function symbols.
- Added a Core-only architecture guard that fails CI if legacy verifier/settlement fallbacks are reintroduced.
- Raised the Woo development adapter runtime floor to PHP 8.1 and aligned CI with PHP 8.1/8.3.
- Re-ran the complete CI matrix after legacy removal; M4 Docker smoke and the nine-scenario WordPress 6.9.4 + WooCommerce 10.4.3 M5 migration matrix remain green.

## M4 complete / M5 compatibility gate passed

- GitHub Actions release matrix is green across Woo syntax on PHP 7.4/8.1/8.3 and Core/regression on PHP 8.1/8.3.
- M4 production-shaped Docker smoke passes end-to-end create → idempotent replay → TRON verification → settlement → SQLite reload → signed webhook failure/backoff/retry/recovery.
- PHP PDO SQLite persistence, uniqueness, transaction, rollback, and outbox tests execute successfully in CI.
- M5 WordPress 6.9.4 + WooCommerce 10.4.3 acceptance gate passes all nine V0.3.0 migration scenarios.
- Corrected the headless TRON mainnet USDT contract default to `TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t`.
- Packaged the M5 acceptance harness as a standard plugin ZIP for WordPress Playground.
- Added portable Woo order locking: MySQL/MariaDB retains `GET_LOCK()`; unsupported database layers use a non-autoloaded atomic WordPress option lock with same-request re-entrancy.
- The next M5 step is controlled removal/deprecation of duplicated legacy payment-domain execution paths.

## M5 RC2 — Real Woo compatibility gate and legacy transient-state repair

- Added a real WordPress/WooCommerce acceptance harness using a WordPress Playground Blueprint pinned to WordPress 6.9.4, PHP 8.3, and WooCommerce 10.4.3.
- Added nine migration scenarios backed by real Woo orders and the plugin's real WordPress tables, with deterministic TronGrid responses supplied through WordPress HTTP interception.
- Added `m5-real-woo-playground` GitHub Actions gate and build/run scripts for the disposable acceptance bundle.
- Fixed V0.3.0 `tx_submitted` compatibility by normalizing the legacy transient status to Core `waiting_payment` during hydration.
- Added mapper and settlement regressions for the transient-state repair.
- Current locally executable behavioral count is 119 PASS / 0 FAIL; standalone Woo build and Playground bundle construction pass. The real Playground execution remains an external CI gate because this execution environment cannot fetch the CLI.

## M5 RC1 — WooCommerce application-adapter migration

- Added `SF_Crypto_Pay_Core_Application`, implementing Core payment, transaction, lock, clock, event, and verifier ports over the existing V0.3.0 WooCommerce persistence/runtime contracts.
- Routed normal Woo invoice/payment creation through `PaymentApplicationService::create()` while preserving `sf_crypto_invoices`, gateway/options, order metadata, and compatibility identifiers.
- Routed real-chain transaction submission through `PaymentApplicationService::submit()` so Core now owns provider verification, duplicate transaction ownership, invoice state transitions, and confirmed-chain settlement state.
- Kept Woo-specific order eligibility, rate limiting, compatibility notes/meta, sandbox settlement, and `payment_complete()` in the Woo adapter.
- Added fail-closed behavior: once Core processing starts, Core/persistence failure no longer replays the legacy verifier/settlement path and instead enters manual review.
- Added interrupted `paid_confirmed` recovery/backfill support without re-verifying a confirmed transaction.
- Added four Woo/Core creation-adapter tests and expanded full settlement coverage to nine tests.
- Current local executable behavioral count is 117 PASS / 0 FAIL, with standalone Woo bundled-Core build verification passing.
- M5 remains an RC compatibility gate until exercised against a real WordPress/WooCommerce test installation with representative V0.3.0 persisted data.

## M3 checkpoint — Payment domain extraction

- Added platform-neutral Payment, Invoice, Transaction and TokenAmount domain models.
- Added PaymentRepository, TransactionRepository, LockManager, Clock, EventPublisher and VerifierRegistry ports.
- Added PaymentApplicationService with locked preflight, unlocked provider verification and locked final settlement.
- Added atomic transaction-claim contract for replay/race protection.
- Added WooCommerce/Core compatibility mapper without renaming V0.3.0 persistence keys.
- Added 17 new automated tests (14 payment-domain + 3 mapping); repository now passes 89 automated tests plus standalone build verification.
- Preserved the existing Woo settlement runtime pending the later dedicated adapter cutover.

## Unreleased — Core-routed Woo migration checkpoint

- Added `SF_Crypto_Pay_Core_Bridge` as the compatibility facade between WooCommerce and platform-neutral Core.
- Added a WordPress implementation of the Core HTTP-client port.
- Switched the WooCommerce verification/settlement path to Core on PHP 8.1+ while retaining a defined legacy rollback/fallback path.
- Added a standalone WooCommerce build that vendors Core into the plugin package.
- Added a build-level check proving the packaged plugin resolves its bundled Core outside the repository layout.
- Added Core-owned verification disposition policy for confirmed, retryable, rejected, and manual-review outcomes.
- WooCommerce settlement regression now asserts that successful real verification actually used Core.
- Increased the checkpoint suite to 73 passing automated checks.

## Unreleased — M1/M2 extraction checkpoint

- Added dependency-free V0.3.0 regression harness for TRON/USDT verification.
- Added payment-service/order-guard, advisory-lock, full settlement, duplicate-TX, rate-limit, and interrupted-settlement regression coverage.
- Added executable PHP 8.1+ platform-neutral Core with TRON address codec, large-integer helpers, USDT amount formatting, HTTP port, verification DTOs, and TronGrid verifier.
- Added legacy/Core conformance tests so the extracted verifier can be compared against V0.3.0 behavior without rewiring the production plugin.
- Added project-wide `tools/test.sh` and expanded GitHub Actions CI.
- Kept the imported WooCommerce V0.3.0 runtime code unchanged at this checkpoint.

## Unreleased — standalone repository extraction

### Added

- Crypto Payment Core standalone repository structure.
- Imported Spatial Flow Crypto Pay Trial V0.3.0 as the WooCommerce compatibility baseline.
- Architecture, roadmap, migration, and security documentation.
- Import integrity manifest.
- PHP syntax CI workflow and local verification script.

### Compatibility

- No runtime identifier rename is performed in this baseline.
- No payment verification or settlement behavior is intentionally changed.
## M4 release-candidate checkpoint — Headless self-hosted runtime

- Added a standalone `/v1` HTTP API around the platform-neutral payment application service.
- Added mandatory Bearer API-key authentication and mandatory `Idempotency-Key` for payment creation.
- Added TRON/USDT-only asset validation at the M4 API boundary.
- Added SQLite/WAL persistence adapters for payments, transaction claims, idempotency keys, and durable webhook outbox events.
- Added cross-process file locks combined with SQLite transactions so settlement persistence and outbox writes share the same critical transaction.
- Added HMAC-SHA256 webhook delivery with durable retry state and exponential backoff.
- Added Docker Compose packaging for the API and webhook worker.
- Added liveness/readiness endpoints, structured JSON request logging, and an OpenAPI 3.1 contract.
- Added 14 headless API tests and 7 real SQLite integration tests. The current execution container lacks `pdo_sqlite`, so the SQLite suite is locally skipped and configured to execute in CI instead of being reported as passed.

- Added 3 real-network contract tests using local HTTP servers for Tron provider verification and webhook failure/retry/HMAC recovery.
- Added 6 SQLite-engine/schema shadow tests to exercise the actual schema, persistence, replay uniqueness, and rollback semantics even when the local PHP runtime lacks `pdo_sqlite`.
- Added `docker-compose.smoke.yml` with production API, real SQLite, fixture TronGrid service, webhook receiver, and end-to-end smoke runner.
- Added the `m4-docker-smoke` GitHub Actions release gate; the runner calls the real `runtime/bin/dispatch-webhooks.php` entrypoint.
- Local behavioral count is now 112 PASS / 0 FAIL, with the 7 PHP PDO SQLite tests still explicitly gated on an environment that provides `pdo_sqlite`.
