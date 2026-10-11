# TRON Mainnet Live Acceptance — proof and staging contract

**Status:** Read-only public mainnet verification **PASS**; first-party merchant-funded
WooCommerce end-to-end payment **NOT YET RUN**.

This document distinguishes evidence that is already verified from the
separate, real-funds merchant acceptance that requires an authorized wallet.

## A. Real mainnet read-only evidence — PASS (2026-10-10)

- Workflow: `.github/workflows/tron-mainnet-readonly.yml`
- Executable: `tests/live/tron-mainnet-readonly.php`
- Successful network run:
  https://github.com/Th23144/crypto-payment-core/actions/runs/38047370903
- The script fetched recent **confirmed mainnet USDT Transfer** events from the
  official TRON USDT contract through TronGrid (no mock HTTP client), selected
  a real transaction ID/recipient/raw amount, and invoked the actual
  `TronGridUsdtVerifier` using the real upstream provider.
- Independently verified correct token, receiver, amount and confirmed block
  timestamp. A real verified sample hash in successful CI was
  `14557f06beab36dee3e262dbdc12cf0da6ee8263dda47b212b57358818879ffd`;
  2,139 USDT; block 86,985,890 at 2026-10-10 11:08:00 UTC.
- Negative cases: wrong recipient, amount greater than actually transferred,
  and presenting a confirmed historical transfer against an invoice supposedly
  created **15 minutes later**. All correctly reject.
- To avoid TronGrid CI runner rate limits, subsequent negative assertions
  replay the **identical bytes recorded from the first live response** within
  the same process. They test the **verification logic on real provider data**,
  not repeated live API availability. The provider response is not fabricated.
- The script does **not** send funds, create a prior invoice or settle a
  merchant-owned WooCommerce order. It must not be presented as proof of such.

Optional private GitHub Actions secret `CPC_TRON_API_KEY` may be configured
if public rate limits impair reliability. Never commit provider credentials,
API keys, wallet private keys, mnemonics, or seed phrases.

## B. Live WooCommerce end-to-end: staged and waiting on real transfer

The repository includes `tests/live/woo-tron-payment.php` as a **two-phase
staging-only** acceptance tool. It must run in an isolated WordPress staging
instance with an actual MySQL/MariaDB persistent database, the current built
WooCommerce plugin and network connectivity. The two invocations MUST use
the **same** WordPress database and installed plugin.

**Do not run on production.** The tool rejects
`wp_get_environment_type() === 'production'` and requires the explicit
environment acknowledgement
`CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY`.
Set `WP_ENVIRONMENT_TYPE=staging` in that WordPress staging site's
`wp-config.php` (or select a local/development environment).

The tool never connects to a wallet, constructs a transfer, signs a message,
or sends money. Only the wallet owner can initiate the payment.

### 1. Prepare a fresh invoice **before transferring**

Select a public receiving address controlled by the merchant (not a dummy
or exchange deposit address that may route deposits unpredictably), and choose
a small positive 0.01–5.00 USDT test amount (e.g. 1.00 USDT).

```bash
export CPC_WP_ROOT=/absolute/path/to/isolated/staging/wordpress
export CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY
export CPC_TRON_RECEIVER='TRON_PUBLIC_RECEIVER_ADDRESS'
export CPC_TRON_AMOUNT_USDT='1.00'
php tests/live/woo-tron-payment.php prepare
```

The tool configures **this disposable staging site only** to real TRON
mainnet, creates the Woo order and Core-backed invoice, checks the exact
receiver/amount and stores the actual invoice's UTC `created_at` in the
WordPress database. Record the returned order ID, invoice ID, amount,
public receiver, and expiry. **Do not predate invoices**, manually insert
paid records or reuse a historical on-chain transaction.

### 2. Mandatory read-only pre-send gate

On the SAME persistent staging Docker host, run
`bash tools/tron-staging.sh preflight` immediately before accessing the
sending wallet. A `pre_send_gate_pass` receipt is required: the unpaid
on-hold Woo order, original waiting invoice, immutable recipient/amount/time,
TRON mainnet USDT settings, zero transaction claims and at least 15 minutes
of remaining invoice validity must all agree. The check makes **no state
writes** and cannot prove wallet ownership. The operator must separately
verify control of the receiver and exact network, amount and token in the wallet.
Any preflight error means **do not send**, even if `prepare` succeeded.

### 3. Make a genuine small transfer outside the software

From a wallet **the operator controls**, transfer real **USDT-TRC20 on TRON
mainnet** to precisely the public receiver printed by the prepare command.
Transfer at least the expected amount before invoice expiry, allow network
confirmation and note the 64-hex transaction hash. Token/chain/receiver errors
can cause permanent loss of funds. Consider TRON network fees and keep the
amount small.

Do not give ChatGPT or GitHub any private key, seed phrase, wallet recovery
phrase, signature, login credential or withdrawal authorization.

### 4. Verify and settle that exact invoice

```bash
export CPC_WP_ROOT=/absolute/path/to/THE_SAME/staging/wordpress
export CPC_LIVE_TEST_ACK=ISOLATED_STAGING_ONLY
export CPC_TRON_TX_HASH='64_HEX_CHAR_CONFIRMED_HASH'
php tests/live/woo-tron-payment.php settle
```

Checks:
- Real confirmed TronGrid network proof, non-mocked.
- Exact original invoice/receiver/expected raw amount and saved timestamp.
- The acceptance harness additionally compares the persisted ledger block
  time to the **authoritative previously stored invoice creation time** and
  requires the real chain transfer to be **on or AFTER** the invoice creation.
  Core's legacy five-minute tolerance is not sufficient to pass this test.
- Core payment accepted and WooCommerce order marked paid.
- Exactly one unique transaction claim stored in the Woo database.
- Re-submitting the same hash to the already paid order is idempotent.
- Any provider/rate-limit/mismatch failure is reported; it is not treated as
  a successful payment. The operator inspects live order status before retry.

**Acceptance is NOT complete** until the operator independently validates
this before-and-after record from the same isolated staging database and
provides a real transaction receipt reference. Do not use someone else's
existing public transfer with an invented invoice time to check this box.

## C. Remaining limitations and release gates

- One controlled 1–5 USDT payment cannot replace provider outage drills,
  confirmation-depth edge cases, reconciliation and restore tests, real
  concurrent traffic, device-level wallet UX, or operational incident drills.
- A successful one-chain USDT transaction does not prove EVM/Solana/Bitcoin
  live networks; every chain has its own verification and custody boundary.
- The Core-only WooCommerce adapter must still remain fail-closed on
  incorrect receiver, amount, token, network, old transaction and duplicate hash.

## D. Security regression added before live acceptance

`core/src/Tron/TronGridUsdtVerifier.php` now rejects malformed raw
Transfer amounts, instead of stripping characters such as a negative sign,
decimal point or exponent notation. A missing/nonpositive block timestamp
is also rejected rather than skipping old-transaction checks.
`tests/regression/run.php` covers both cases.

This hardening is independently exercised by the regular PHP CI and must
remain green before anyone transfers real funds.

## E. Dedicated persistent staging deployment and guardrails

The reproducible deployment is documented at
`deploy/tron-staging/README.md`. It uses `deploy/tron-staging/compose.yaml`,
`deploy/tron-staging/Dockerfile`, and `tools/tron-staging.sh`.

- WordPress 6.9.4/PHP 8.3 + WooCommerce 10.4.3 + MariaDB 11.4, with
  separate named WordPress and database volumes.
- Only Docker-internal services; no internet-facing WordPress or MySQL port.
- Random locally generated database/root/admin passwords in untracked
  `deploy/tron-staging/.env.local`.
- Commands: `init`, `prepare`, `settle`, `status`, `stop`.
- Re-initializing after `stop` uses the SAME durable database and does not
  overwrite an existing Woo/Core plugin or pending acceptance record.

Successful smoke test:
https://github.com/Th23144/crypto-payment-core/actions/runs/38062647854

The test built the staging Docker images, installed the real Woo/Core plugin,
created a waiting 1.00 USDT test invoice without sending funds, restarted
the containers, and confirmed the original invoice/order/status persisted.
It also ran *negative-only* provider fixtures for transfers 60 seconds before
invoice creation and 2 hours after creation (after expiry); both failed
**before** Woo settlement, left the Woo order unchanged, and wrote no ledger
claim.

**Crucial qualification:** that runner was temporary GitHub infrastructure,
not the merchant's permanent staging host. A separate operator-managed
Linux Docker host must be provisioned before real money is involved.
Issue #3 stays open and no real USDT is requested in CI.
