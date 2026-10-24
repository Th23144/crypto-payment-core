# Watch-only incoming transfer discovery — first implementation slice

**Status:** standalone read-only feature branch. No automatic payment settlement,
Woo order update, address-ownership claim, signing, refunds or fund custody.
Safe to test only with synthetic fixtures, or separately authorized public
provider queries. This is NOT a production auto-payment release.

## Implemented

- Platform-neutral Core port `IncomingTransferDiscovery` and query/page/candidate
  models; other chain families can implement the same read-only port later.
- TRON adapter `TronGridIncomingTransferDiscovery` for USDT TRC20 transfer
  history on mainnet / Nile / Shasta.
- Uses the official `GET /v1/accounts/{address}/transactions/trc20` endpoint,
  `only_confirmed=true`, `only_to=true`, exact token contract,
  `order_by=block_timestamp,asc`, bounded UTC timestamps, max page 200,
  and unchanged filtering across `meta.fingerprint` pagination.
- Revalidates token contract, receiving address, sender/receiver encoding,
  six-decimal raw amount and block timestamp even if provider-side filters
  claim to have filtered them. Suspicious responses fail the whole page.
- HTTP errors, invalid/missing data, malformed cursor and a full page missing
  continuation fail closed. One scan call issues one GET; it **never POSTs**.
- Optional explicit CLI `runtime/bin/discover-tron-transfers.php` for a
  **single ≤24h page query** with safe JSON candidate output. No DB opened.
- Offline fixtures: `php tests/discovery/run.php` (wired into `./tools/test.sh`).

Official API reference:
https://developers.tron.network/reference/get-trc20-transaction-info-by-account-address

## Example for a disposable TESTNET observation

This is documentation, not a command to run on historical paid staging.

```bash
export CPC_WATCH_ONLY_ACK=READ_ONLY
export CPC_DISCOVERY_NETWORK=nile
export CPC_DISCOVERY_RECEIVER='PUBLIC_NILE_WALLET_ADDRESS'
# CPC_DISCOVERY_CONTRACT defaults to the published Nile test USDT contract.
php runtime/bin/discover-tron-transfers.php \
  2026-10-23T00:00:00Z 2026-10-23T01:00:00Z
```

A Shasta custom test USDT contract must be explicitly set via
`CPC_DISCOVERY_CONTRACT`. For a next page repeat **the same** UTC bounds
and network/contract/receiver, adding `next_cursor` as the third argument.
CLI requires opt-in, accepts no private key and **never writes**.

## Critical trust boundary: discovery is not payment proof

1. The history API provides **candidate transaction IDs**, not authoritative
   proof that any specific invoice was paid. Confirmation/finality policy and
   transaction execution must be re-checked using the independent chain
   verifier, *after* the candidate is associated with an invoice.
2. A merchant may reuse the same receiving wallet across several orders.
   **Amount plus wallet address plus approximate time is NOT unique evidence**
   that a specific buyer paid. If there are competing invoices, or a single
   chain tx has several token Transfer events, do not guess. Flag for review.
   Either allocate unique receiving addresses per payment, or build an
   independent correlation mechanism before unattended settlement.
3. Do not call `PaymentApplicationService::submit()` or
   `WC_Order::payment_complete()` directly from discovery. The unresolved
   invoice expiry/immutable contract security gate in
   [Issue #11](https://github.com/Th23144/crypto-payment-core/issues/11)
   ([PR #12](https://github.com/Th23144/crypto-payment-core/pull/12)) must
   be accepted before integrating settlement.
4. A future persistent polling worker needs durable per-asset/per-wallet
   checkpoints, overlap/replay policies, stable ordering across same-timestamp
   transfers, constrained rescan lookback, rate-limit backoff, crash recovery,
   multiple-merchant isolation, idempotency, and finality handling.
   **No daemon, scheduled worker or automatic settlement exists in this PR.**
5. Late receipts remain in the **merchant's own wallet**, and only merchants
   decide how to handle them. This non-custodial system never auto-refunds.

## Safe payment correlation — stacked proposal (PR #14)

The self-hosted headless Runtime **already has non-reusable receiving-address
inventory** in `receiving_addresses`; ordinary explicitly supplied
`receiver_address` payments may reuse the same merchant wallet.

`SqliteIncomingTransferCorrelator` now makes a read-only decision per
`IncomingTransferCandidate`:

- `matched_pending_verification` **only** if the candidate belongs to the
  exact configured TRON mainnet USDT contract; its transaction ID, sender,
  receiver, raw amount and block time are syntactically valid; the incoming
  address is in `assigned` inventory and bound to the **same payment ID**;
  no other payment in the local Runtime has ever used that canonical receiving
  address (including paid/historical/direct orders); the payment's immutable
  asset fingerprint matches; the invoice is unpaid and accepts full payment;
  the transfer amount covers the required amount; and the confirmed on-chain
  block time is within the original invoice creation/expiry window.
- A locally `expired` invoice can still produce a **verification candidate**
  if the chain transfer itself was on time. It must pass the independent Core
  verification and [Issue #11](https://github.com/Th23144/crypto-payment-core/issues/11)
  settlement fix before any order can be marked paid.
- `already_claimed` if the exact chain+hash already appears in the ledger.
- `manual_review` for every ambiguous, shared, direct-only, missing,
  mismatched, underpaid, late, stale-asset, partial-payment or unsafe-policy
  condition; it returns **no payment ID** for these failures.
- A page with two transfer events sharing a chain+hash is rejected for
  automatic attribution at the **page boundary**. A future durable worker
  must additionally deduplicate across pages, refresh assignments under a
  transaction lock, handle merchant tenancy and verify all token transfer
  events on the actual chain.
- Currently only `TRON:USDT` **mainnet headless Runtime** is eligible
  for the local matching repository. Nile/Shasta are discoverable by the
  separate watch-only provider adapter, but a corresponding runtime asset
  configuration and isolated test environment must be built before matching
  and automatic settlement can be supported there.

This is **NOT an automatic payment decision**: it never calls
`PaymentApplicationService::submit()`, writes an order, claims a tx hash,
issues a webhook, or calls a wallet API. It produces only a reviewable
candidate for future independent verification and locked settlement.

Run offline SQLite regressions with `php runtime/tests/correlation.php`
(requires `pdo_sqlite`). They cover unique assignments, cross-invoice shared
wallets, historic payment reuse, missing assignment, wrong network/contract,
underpayment, time bounds, delayed verification, repeated hashes, already
claimed receipts, partial and incompatible invoice states.

### Product boundary

Crypto Payment Core is non-custodial. Funds go to the merchant's configured
wallet. Late money is logged/reviewed, never automatically accepted or
refunded by the platform; only the merchant decides any outbound refund.

## Durable watch-only polling (stacked PR #15)

This stage adds a persistent scan worker, not automatic settlement. It is not deployed or scheduled.

- Uses headless assigned TRON mainnet USDT receiving addresses and existing payment IDs. Direct-only wallets are not eligible for automatic correlation.
- Adds SQLite `watch_scan_state` (bound receiver/network/contract/provider, 1-hour window, pagination cursor and durable watermark) and `watch_observations` (untrusted candidate records and preliminary correlation decisions). It does not modify actual settlement `transactions` or `payments`.
- Scans one hour at a time with five-minute overlap between completed windows; stops at least two minutes before the local UTC clock. Backlogs catch up over successive bounded iterations.
- Persists each page of observations and its cursor atomically; provider/DB failure leaves the previous checkpoint intact. Stale concurrent changes cause rollback.
- Repeated identical candidates are deduplicated; distinct transfer observations with the same chain and transaction hash are downgraded to manual review, including observations from other pages and wallets. Without a trusted per-log identifier, bitwise-identical duplicate events remain a limitation requiring a full independent receipt check later.
- Limits one run to 10 wallets and 3 pages each by default (max 100/20). Priority is oldest checkpoint, not always the first wallet; more than 1000 assigned wallets requires a redesigned sharding policy.
- Does not call payment settlement, write orders, send webhooks, sign, custody or refund any funds.

### Opt-in one-shot CLI

`runtime/bin/poll-tron-incoming.php` performs one bounded iteration. It is designed to be called by an externally configured scheduler **after acceptance**; the PR does not deploy cron, systemd or a daemon.

Requires `CPC_WATCH_ONLY_ACK=OBSERVE_ONLY`, the normal protected headless Runtime configuration and SQLite path. It supports only the vetted TRON mainnet endpoint and USDT contract in this slice, not testnet write environments. Optional bounds are `CPC_WATCH_TARGET_LIMIT` and `CPC_WATCH_PAGE_LIMIT`.

### Validation and known release blockers

- SQLite mock-source fixture: `php runtime/tests/watch-polling.php` (resume, rollback, overlap, duplicate downgrade, fairness, no payment-ledger mutation).
- Python SQLite shadow gate: `python3 runtime/tests/sqlite_schema.py` (new schema + persistence on reconnect).
- `tools/test.sh` includes these tests, but CI had insufficient hosted runner minutes: **there is no actual PHP / PDO SQLite PASS yet**.
- No merchant tenancy partitioning, production scheduler, durable finality/reorg handling, authenticated on-chain log-index uniqueness, locked settlement recheck or payment completion exists here.
- PR #12 / Issue #11 and all real database, provider and WooCommerce gates must pass before considering any automatic order completion.

## Independent receipt verification and locked recheck (stacked PR #16)

This next slice connects persisted observations to the existing Core TRON transaction verifier, **without issuing a settlement command**.

- One-shot CLI `runtime/bin/review-tron-receipts.php` explicitly requires `CPC_WATCH_ONLY_ACK=OBSERVE_ONLY` and the vetted TRON mainnet TronGrid + USDT contract. It is **not deployed or scheduled**.
- Selects only preliminary uniquely matched observations. Calls `TronGridUsdtVerifier::verify()` with exact hash, stored invoice receiver, expected raw amount and creation time, completely **outside** a SQLite transaction.
- Rechecks observed vs independently verified sender, receiver, amount and exact UTC block second; incorrect, missing or untrusted proof goes to manual review. A provider outage is retryable with bounded exponential delay and maximum eight attempts.
- Starts `BEGIN IMMEDIATE` after provider I/O. Re-reads the original payment and observation snapshot, then re-runs current invoice ownership checks and transaction-hash collision detection before writing only the separate `watch_receipt_reviews` audit table.
- Concurrent invoice changes during a network request invalidate the stale response and skip its audit write. Changed receiving-address allocations, expired-in-window mismatches, already claimed transactions, new conflicting events and duplicate hash events are unsafe.
- A positive provider verification is called `verified_review_only`: it is **not** an authorization to call `PaymentApplicationService::submit()` or Woo `payment_complete()` and has no effect on the existing `payments` or `transactions` tables.
- If a later discovery page reveals another **distinct** TRC20 Transfer event using the same chain and hash, the persisted prior positive receipt review is downgraded to `manual_review` in the same SQLite transaction, and its associated payment ID is cleared.

### Why this is not automatic payment acceptance

The existing TronGrid verifier checks a matching Transfer event, but a successful response does **not** establish unique event identity across the complete transaction receipt, nor does it alone prove finality under the target chain's threat model. This slice intentionally does not construct a complete receipt/log-index proof or sign any wallet transaction. A future final settlement gate must inspect every relevant Transfer event, independently establish finality, take an exclusive payment lock and satisfy the unmerged Issue #11 / PR #12 invoice time/configuration policy.

### Offline regression and release block

- `php runtime/tests/receipt-review.php`: independent verifier mock; positive review-only; sender/receiver/amount/time mismatches; temporary provider failure/retry/backoff; invoice changes during I/O; changed allocations; ledger replay; multi-event hash ambiguity; retroactive review invalidation; no settlement.
- `python3 runtime/tests/sqlite_schema.py`: checks the additional audit table.
- `tools/test.sh`: includes the receipt review suite after the SQLite polling suite.
- GitHub hosted runner capacity is still blocked. **No actual PHP/PDO SQLite acceptance PASS is recorded** for these added changes, and no testnet or production chain transaction was made.

## Complete solidified TRON receipt gate (stacked PR #17)

**Implemented as review-only, not automatic settlement.** TRON official documentation distinguishes TronGrid indexed history from the SolidityNode's solidified transaction body and execution receipt. The latter is required for full TRC20 execution inspection.

- Platform-neutral `SolidifiedReceiptInspector` contract; first adapter `TronSolidifiedReceiptInspector` for TRON mainnet USDT.
- Requests **both** `POST /walletsolidity/gettransactionbyid` and `POST /walletsolidity/gettransactioninfobyid` for the **same exact hash**, using the configured first-party endpoint. No signing or blockchain write.
- Requires matching solidified transaction ID, a single `TriggerSmartContract` transaction body, successful solidified execution receipt, valid positive block number and exactly matching full block timestamp.
- Iterates **all** receipt logs, including nonmatching contracts. Exactly **one** canonical `Transfer` event may exist in the entire transaction, and its contract, sender, receiver, 256-bit raw amount and time must match the observed candidate. Any additional Transfer event, malformed topic, wrong token, mismatch, missing log or failed execution is `manual_review`.
- If the solidified body or receipt is not yet available, API is rate limited, or its response is malformed, return `retryable` rather than pretending the transfer was lost or confirmed.
- New one-shot `runtime/bin/review-tron-solidified.php` requires `CPC_WATCH_ONLY_ACK=OBSERVE_ONLY`. It reads only preliminarily verified observations from PR #16 and performs **provider network I/O outside SQLite**. Under `BEGIN IMMEDIATE`, it rechecks the original observation, independent receipt review, original invoice contents, wallet attribution, and transaction-hash ownership. Decisions persist separately in additive `watch_solidified_reviews`; the strongest result is `solidified_review_only`, never `paid_confirmed`.
- If a later scanner page introduces a different transfer event for an already reviewed transaction hash, `SqliteWatchStore` downgrades **both** initial receipt and solidified audit records to manual review inside the same SQLite transaction.
- Does NOT call Core `submit()`, create a settlement ledger claim, mark WooCommerce orders paid, broadcast transfers, custody funds or issue automatic refunds.

### Verification / remaining safety gates

- `php tests/solidified/run.php` includes synthetic SolidityNode body/receipt fixtures, unexpected multiple Transfer events, hash/contract/amount/receiver/time mismatch, failed execution, missing solidified receipts, retries and no provider write.
- `php runtime/tests/solidified-review.php` adds in-memory SQLite fixture cases: durable positive review only, idempotent review, mismatch, retry/backoff, network I/O outside DB transaction, payment/assignment changes in flight, ledger replay and retrospective downgrade.
- `tools/test.sh` and `runtime/tests/sqlite_schema.py` are extended. These tests are **not claimed green** without actually executing PHP and SQLite CI.
- Further required before unattended settlement: actually passing full CI/DB/WordPress gates; merging and validating Issue #11 expiry/config snapshot fix; a locked Core settlement authorization integrating solidified proof (not merely reading a `*_review_only` field); provider fault tolerance and watcher operational monitoring; Woo-specific per-invoice address allocation and merchant isolation. No production rollout is made here.

Official sources: https://developers.tron.network/docs/confirmation-semantics and https://developers.tron.network/reference/gettransactioninfobyid-1

## Locked Core preflight before any future automatic settlement (stacked PR #18)

- Synced **exact Core `Invoice.php` change from PR #12**: the deadline rule evaluates the transaction's chain block time. An on-time transfer processed after local expiry can pass validation; a transfer whose block time is after expiry cannot be auto-accepted. The Woo-specific PR #12 changes remain an independent required merge and acceptance gate.
- Introduced `AutomaticSettlementPreflight` in Core, `AutomaticSettlementEvidenceStore` and `ExclusiveAddressCorrelator` interfaces, with SQLite-backed trusted review evidence and existing exclusive receiving-address matching in Runtime.
- The preflight acquires the **same `payment:<id>` lock** used by the Core transaction settlement service. Its Runtime evidence adapter requires an active SQLite transaction; it does not accept a frontend, webhook or user-provided `verified=true` value.
- Reads three local audit stages (discovery, exact-hash independent verifier and solidified complete receipt inspector); checks they refer to the same payment and transaction, exactly one local observation uses the chain+hash, and that scan scope still matches the configured mainnet USDT receiver/contract/provider.
- Rechecks immutable asset fingerprint, canonical receiving address, current exclusive allocation, invoice status, original creation/expiry time from the chain block, exact verified receipt times, solidified block number, sufficient full raw amount, and absence of any prior transaction ledger claim.
- Allows locally `expired` but actually on-time chain payment to pass *preflight only*. True late transfers, shared wallets, missing expiry, unrecognized review status, partial/late-accept policies, conflicting claims or changed asset configuration return `manual_review` without a payment ID.
- **Preflight success is `preflight_passed_not_authorized`: a diagnostic, not an authorization token.** The Core service does NOT claim transactions, update `payments`, complete Woo orders, publish events, sign transactions or refund. This is not yet an automated settlement API and it is deliberately not connected to `submit()`.
- Regression fixtures in `php runtime/tests/auto-settlement-preflight.php` use disposable in-memory SQLite, include chain-time/delayed handling and multiple malicious/stale data cases. They are wired into `tools/test.sh`.

**Remaining mandatory work:** implement atomic final settlement path that repeats proof checks and verification under its own lock, validate all tests (including PHP 8.1/8.3, PDO SQLite and Woo), reconcile/merge PR #12, establish Woo merchant-per-invoice address issuance/isolation, and complete on-chain/testnet acceptance before enabling automatic order completion. No CI PASS or production readiness is claimed in this PR.

## Experimental atomic Core settlement (stacked PR #19)

**Code exists only; disabled by default, not wired to Woo, REST, cron or any production payment worker.** The previously locked diagnostic preflight is reused inside the same final settlement transaction without recursively acquiring the payment lock.

### Strict settlement transaction

1. Acquire `payment:<payment-id>` lock. Read all persisted local discovery, independent receipt and SolidityNode full-receipt evidence. Revalidate immutable asset, merchant receiver assignment, unique invoice correlation, amount, chain timestamp, expiry and global chain/hash claim. Release lock.
2. Outside all locks, call `SolidifiedReceiptInspector` again to obtain a **fresh full solidified transaction and execution receipt**, requiring a single valid Transfer event. A failed/retryable proof never updates payment state.
3. Acquire the SAME payment lock again using the Runtime's SQLite **PDO-tracked atomic transaction with an up-front no-row UPDATE to reserve its writer lock** (`SqliteImmediateSettlementLockManager`) sharing the existing Runtime lock directory and same PDO database for payment, transaction and event repositories.
4. Repeat the **entire** `AutomaticSettlementPreflight::assessInsideSettlementLock` against CURRENT SQLite data. Compare the candidate with the initial snapshot and match fresh block height and UTC timestamp. If any detail changed, return not-settled with no transaction or order update.
5. On success, construct a Transaction entirely from trusted locked observation data, invoke `Invoice::assertConfirmable` and `Invoice::recordConfirmedTransaction` with PR #12 chain-time expiry rules, claim the transaction by unique `(chain_code, tx_hash)`, save the paid invoice and write the durable `payment.confirmed` / `payment.overpaid` outbox event. ALL three persistent writes occur in ONE SQLite transaction. Any exception rolls back **all three**; no wallet write is performed.

### Release controls and prerequisites

- `AtomicAutomaticSettlementService` accepts `experimentalEnabled=false` by default, returning `atomic_settlement_disabled`. It is **not registered or exposed** by any Runtime API, CLI, WooCommerce plugin, or timer. The only opt-in construction is within isolated mock-provider regression tests.
- The Core's ordinary user-submitted transaction path remains independent and unchanged; these changes do not weaken existing manual verification or introduce automatically triggered callbacks.
- This slice supports only uniquely assigned headless Runtime TRON **mainnet** USDT receiving addresses. Woo currently uses shared merchant wallets; it cannot be connected until a separate per-invoice receiver inventory and tenant isolation strategy is designed, validated and accepted.
- A successful atomic test does NOT establish safety of the full product stack: pending PRs #12–#18 must be reconciled, all required PHP 8.1/8.3, SQLite, MySQL/MariaDB, WordPress/WooCommerce and multi-network tests must actually run; CI hosted runner minutes were previously depleted. No hosted CI PASS is claimed.
- `php runtime/tests/atomic-auto-settlement.php` includes synthetic SQLite cases for disabled-by-default, delayed verification of on-time payment, only-once transaction claim/outbox, real-time finality mismatch, changes mid-provider I/O, shared receiver, duplicate chain/hash and **injected post-outbox exception** proving transactional rollback of all settlement state.
- PR #19 remains draft and unmerged. There is no production scheduler, no blockchain funds moved, no automatic refunds, and no historical paid Nile/Shasta dataset migration.

## Merge gate

The current GitHub Free Actions hosted-minutes restriction prevents actual
PHP 8.1/8.3 and full integration jobs from running. Do not mark this PR
tested or merge it before the targeted PHP test suite, full Core/Woo tests,
real-network mock stack, CLI smoke and data migration gates actually pass.
The watch-only feature branch does **not** touch preserved Nile/Shasta
paid orders or an isolated restore container.
