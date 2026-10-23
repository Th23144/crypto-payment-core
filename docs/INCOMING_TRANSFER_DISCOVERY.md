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

## Merge gate

The current GitHub Free Actions hosted-minutes restriction prevents actual
PHP 8.1/8.3 and full integration jobs from running. Do not mark this PR
tested or merge it before the targeted PHP test suite, full Core/Woo tests,
real-network mock stack, CLI smoke and data migration gates actually pass.
The watch-only feature branch does **not** touch preserved Nile/Shasta
paid orders or an isolated restore container.
