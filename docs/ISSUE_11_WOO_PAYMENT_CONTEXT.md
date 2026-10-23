# Issue #11 — WooCommerce invoice expiry and immutable TRON payment context

> **Engineering candidate / unmerged.** This page documents proposed behavior
> in [PR #12](https://github.com/Th23144/crypto-payment-core/pull/12). Actual PHP 8.1/8.3, WooCommerce,
> MySQL/MariaDB, and upgrade CI remain mandatory before merge. No local paid
> testnet order, staging DB, or restore image was modified.

## Confirmed product rule: merchant-controlled funds and overdue handling (2026-10-23)

**Owner decision:** An on-chain transfer confirmed strictly after the invoice deadline
must **not** automatically mark the WooCommerce order paid. Flag the verified
late receipt for **manual merchant review**. Do not auto-accept an overdue invoice.

This project is a **non-custodial payment verifier/integration**, not a wallet
custodian or payment escrow. The customer sends funds directly to the merchant's
configured receiving wallet on the selected network. Crypto Payment Core can
verify the transfer, maintain a unique ledger claim, surface the receipt and
notify the merchant; it does **not** possess the merchant's funds or private key.

**Refund decisions and execution belong solely to the merchant.** Do not add
platform-controlled automatic refunds, automatic outgoing wallet transfers,
refund signing, or private-key custody to resolve overdue invoices. Whether to
honor the late payment or refund it is a merchant-side business decision.

This clarifies operational responsibility, not a claim that current PR #12
code has passed real CI or that a merchant notification has been implemented.

## Safety policy

**The confirmed on-chain transfer's block time, not the later webhook/provider
response or merchant verification time, determines when the customer paid.**

- The transfer must be from the correct asset, network and receiver and its
  block timestamp must be **at or after** the invoice's creation timestamp.
  Transactions earlier than creation cannot qualify, even within the verifier's
  historical clock-tolerance window.
- **On-time payment:** an independently verified transfer with block time
  `<= expires_at` can settle, including if verification occurs later or Core
  already recorded the unpaid invoice as expired. This avoids punishing a
  customer for slow provider or merchant service execution.
- **Truly late transfer:** a verified transfer with block time
  `> expires_at` is recorded as `late_payment` and its transaction
  hash is claimed once; the Woo order must **not** be automatically paid.
  Merchant review is required. This preserves the evidence of received funds.
- **Missing or untrustworthy chain time** on an expiring invoice:
  `manual_review` before a transaction claim, never automatic confirmation.
- **No timestamp/no expiry** on an existing legacy Woo row is not silently
  converted into a new invoice or fresh deadline. Review required for a
  previously pending Woo invoice with no creation-time security context.

## V0.3.0 compatibility without untrusted backfill

The V0.3.0 table has a persisted UTC `expires_at` DATETIME but has **no**
immutable contract, provider or receiver-setting snapshot fields.

1. On **new** invoice creation, `SF_Crypto_Pay_Invoice_Service`
   captures an immutable, public-only Woo order metadata array
   `_sf_crypto_invoice_context_v1`: invoice ID, network chain code,
   USDT token, normalized receiving address, normalized token-contract
   address, API origin and UTC expiry. API credentials are **not** captured.
2. Before an unpaid invoice can reach Core verification, the Woo adapter
   checks that exact metadata against the **current** network, contract,
   provider and merchant receiver, as well as the persisted invoice identity
   and deadline. Missing/mismatched context fails closed into manual review
   with **zero provider calls and zero new ledger claims**.
3. It does **not** backfill an old pending invoice using present-day settings:
   these settings are mutable and cannot prove the original invoiced asset.
   An operator must review or recreate affected historical unpaid invoices.
4. Historical **already-paid** invoices retain their original identifiers,
   timestamps and ledger rows. The exact-hash idempotent reconciliation path
   is unchanged; there is no mass data migration or retroactive write.
5. Neither data schema nor plugin version is bumped in this focused patch.
   The new order meta key belongs to the legacy Woo adapter; platform-neutral
   Core does **not** gain a fake `AssetRegistry` entry or assume a fingerprint
   was persisted by old Woo.

## Negative and positive regressions

- Domain: a transaction's on-chain time predates invoice creation; actual
  post-expiry block time; on-time block time but delayed verification; missing
  block timestamp. Only a genuine matching event can settle.
- Domain Mapper: strict UTC DATETIME expiry hydration and malformed date
  rejection.
- Woo creation: snapshot captured exactly once and reused unchanged.
- Woo settlement: on-time-delayed settlement, truly late unpaid order,
  absence of legacy creation context, Nile contract drift, Shasta provider
  drift, receiver drift and exact-hash paid replay.
- Existing concurrency, settlement, multi-chain and V0.3.0 real-upgrade gates
  must be re-executed and confirmed. These new in-memory regressions are
  **not** proof of real MariaDB transaction atomicity.

## Known limits / follow-up

- A WC order metadata snapshot protects against **gateway setting drift**;
  it is not tamper-proof against an administrator/database attacker who can
  rewrite both settings and order meta. Hardening for stronger immutability
  would require schema and threat-model review.
- The existing standalone operator-only Nile/Shasta acceptance script binds
  exact originals independently and is not replaced by this patch.
- No automated incoming-transfer discovery, polling, refund processing,
  full payment finality, mainnet live payment or off-host restore is covered.
- A legacy pending invoice without snapshot intentionally requires review;
  this is a **behavioral compatibility change** to make an unverifiable
  asset fail closed. Explicit operator acceptance and real migration tests
  are required before any release.
- The changes must be tested together against actual Woo, after the GitHub
  Free plan Actions runner minutes renew. Static review alone does not
  justify marking Issue #11 or #6 completed.
