# Issue #6 — TRON testnet fail-closed regression matrix

This matrix extends the **platform-neutral Core verifier** and **Woo/Core settlement** regression tests. All test orders and invoices are isolated **in-memory fixtures**; it does **not** connect to a real database, sign or broadcast transactions, make network calls, contact the operator's Windows/WSL Docker host, or touch previously paid Nile/Shasta records.

## Automated synthetic suite

Run with `php tests/core/run.php` (also run by `./tools/test.sh`).

Test networks are deliberately separate:

| Test family | Provider base | Expected test-USDT contract |
| --- | --- | --- |
| Nile | `https://nile.trongrid.io` | `TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf` |
| Shasta | `https://api.shasta.trongrid.io` | `TG3XXyExBkPp9nzdajDZsozEu4BkaSJozs` |

For **each** network, ten tests exercise:

1. Synthetic valid event baseline and exact network-scoped API request URL
2. Other testnet's token contract -> `wrong_token`
3. Wrong receiver -> `receiver_mismatch`
4. Raw USDT underpayment -> `amount_too_low`
5. Transfer an hour before invoice creation -> `old_transaction`
6. Missing provider block timestamp -> `block_time_missing`
7. Malformed raw token amount -> `amount_parse_failed`
8. Synthetic transport failure -> `tron_api_error`, retryable
9. Synthetic HTTP 429 -> `tron_api_invalid_response`, retryable
10. Token non-Transfer event -> `no_transfer_event`

### Woo/Core settlement regressions (in-memory)

Run `php tests/settlement/run.php` (also run by `./tools/test.sh`).

**Seven additional cases per network (14 tests across Nile/Shasta)** invoke the
actual `SF_Crypto_Pay_Payment_Service::verify_and_settle()` and Core adapter
against fresh fake Woo orders, invoice table and transaction ledger per case:

1. Wrong active testnet mode vs invoice chain => `manual_review`, no provider call or ledger claim
2. Other testnet's token contract in current network provider response => `wrong_token`, no paid order, origin checked
3. Wrong on-chain receiver => `receiver_mismatch`, no paid order
4. Transaction block time before invoice creation => `old_transaction`, no paid order
5. Provider timeout => retryable `tron_api_error`, invoice remains awaiting payment
6. Hash without transaction proof **on selected testnet provider** => retryable `tx_not_found_or_unconfirmed`, no paid order
7. Same chain/hash already claimed by another invoice => `duplicate_tx` before provider lookup, existing claim remains singular

Each test asserts critical Woo invoice/ledger and payment-complete invariants.
The PHP stub is **not** a real MariaDB transaction or WooCommerce installation;
it tests integration call paths under controlled failure inputs.

Only mock `HttpClient` responses are used. All synthetic "valid" outcomes are
**fixture sanity checks**, **not** real chain acceptance, merchant authorization,
Woo settlement, confirmed on-chain transfers, or proof of payment finality.

## Pre-existing separate coverage

- `tests/service/run.php` and `tests/settlement/run.php`: Woo guard rules, ID/hash ownership,
  replay/idempotency, wrong receiver and retry-safe provider failure.
- `tests/mysql/` and `tools/run-mysql-concurrency.sh`: real MySQL/MariaDB race, locks,
  unique claims, rollback and settlement atomicity.
- `tests/live/woo-preflight-old-tx-negative.php`: Mainnet staging
  **negative-only** before-invoice and after-expiry block-time guards.
- `.github/workflows/tron-testnet-staging.yml`: two independent temporary
  WP/MariaDB environments. CI-only TRC-20 metadata fixture never mocks a payment
  `Transfer` success.
- Local operator-supplied Nile/Shasta positive payment reports prove **two
  real TESTNET token transfers + Woo settlements**; those paid databases are
  archived evidence and must **never** be reset, repurposed or mutated for tests.
- Local operator-supplied Shasta backup restoration PASS covers a distinct
  **read-only** isolated copy, not a disposable negative-payment environment.

## Remains pending — must not be falsely checked off

- A **real disposable Woo/MariaDB** Nile/Shasta invoice-level negative gate is still
  pending. The 14 in-memory settlement regressions above are not enough to
  prove database atomicity or actual WordPress callback behavior.
- **Security finding [Issue #11](https://github.com/Th23144/crypto-payment-core/issues/11):**
  Woo's Core Domain Mapper currently drops the persisted `expires_at` and
  immutable asset fingerprint when constructing Core invoices. End-to-end late
  payment policy and contract drift enforcement **must be resolved before
  declaring invoice expiry and immutable contract acceptance complete**.
- Browser/real-DB gate still needs wrong-network/provider/contract drift,
  after-expiry block times, delayed provider verification, cross-invoice duplicates
  and failure-state persistence; tests must not mutate original paid states.
- Separate real-world provider outages/retries, transaction confirmation/finality,
  restart recovery and Woo failure injection with evidence of **no unintended
  order/invoice/ledger writes**.
- Automated incoming transfer discovery / watch-only polling (no hand-submitted hash).
- Mainnet real USDT transfer in Issue #3.
- Browser/SMTP and off-host disaster recovery are outside this test suite.

### CI status and merge rule

GitHub Actions was blocked before job steps in the October 2026 PR #8/#9
runs because the owner's Free private-repo Actions minutes were exhausted,
not because a test assertion failed. New code has **not yet executed on CI**. This PR **must not be merged** until
its own PHP 8.1/8.3 `Core + regression` jobs and existing repository gates
actually execute and return PASS. Keep restore containers and original paid
Docker volumes unchanged.
