# Issue #6 — TRON testnet fail-closed regression matrix

This matrix extends the **platform-neutral Core verifier** tests. It does **not**
create invoices, sign or broadcast transactions, make network calls, contact the
operator's Windows/WSL Docker host, or touch previously paid Nile/Shasta records.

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

- Standalone invoice-level Nile/Shasta negative fixtures against **new disposable**
  ephemeral Woo/MariaDB data, including provider/network/config drift, expiry,
  duplicate hash claims across multiple invoices and cross-network hash rejection.
- Separate real-world provider outages/retries, transaction confirmation/finality,
  restart recovery and Woo failure injection with evidence of **no unintended
  order/invoice/ledger writes**.
- Automated incoming transfer discovery / watch-only polling (no hand-submitted hash).
- Mainnet real USDT transfer in Issue #3.
- Browser/SMTP and off-host disaster recovery are outside this test suite.

### CI status and merge rule

GitHub Actions was blocked before job steps in several runs of
[PR #8](https://github.com/Th23144/crypto-payment-core/pull/8);
that does not prove code tests failed. This PR **must not be merged** until
its own PHP 8.1/8.3 `Core + regression` jobs and existing repository gates
actually execute and return PASS. Keep restore containers and original paid
Docker volumes unchanged.
