# M5 Verification — WooCommerce Adapter Migration

## Scope

M5 changes the WooCommerce integration from an owner of payment-domain behavior into an adapter over the common `PaymentApplicationService` while preserving the V0.3.0 runtime and persistence contracts.

This checkpoint does **not** rename the gateway, database tables, order metadata, REST/AJAX contracts, or `SF_Crypto_Pay_*` compatibility symbols.

## Core-owned behavior in M5

When the Core application layer is available, WooCommerce routes these operations through it:

- payment/invoice creation and create idempotency;
- provider-backed transaction verification;
- duplicate `chain + tx hash` ownership checks;
- invoice verification state transitions;
- transaction claim/persistence;
- confirmed-chain settlement state;
- retryable/rejected/manual-review disposition.

## Adapter-owned behavior in M5

WooCommerce deliberately continues to own commerce-platform concerns:

- order/payment-method eligibility;
- Woo rate limiting;
- Woo order notes and compatibility metadata;
- `payment_complete()` and Woo order state mutation;
- existing database/table projection;
- sandbox-only Woo test settlement;
- customer-facing compatibility responses.

## Failure rule

Once the Core application path is available and has started an operation, an internal persistence/application failure **must not** replay the legacy verifier/settlement path. The operation fails closed to manual review. This prevents double provider requests and dual-path writes.

The legacy path remains only as a compatibility fallback when the Core application layer is unavailable before processing begins.

## Automated coverage added for M5

### Woo/Core application adapter

Four creation-adapter tests prove:

1. first invoice/payment creation is driven by Core;
2. repeated creation reuses the same Core payment/invoice;
3. a cancelled legacy invoice can be replaced through Core creation;
4. a `paid_confirmed` invoice paired with an unpaid Woo order fails closed instead of silently creating another invoice.

### Settlement cutover

The settlement suite now contains ten tests. It explicitly asserts that successful chain verification uses `core_application`, and verifies that a Core persistence failure:

- does not call `payment_complete()`;
- does not replay the legacy verifier;
- consumes the provider response only once;
- ends in manual review.

Interrupted `paid_confirmed` recovery remains covered and backfills the legacy transaction ledger without re-verifying the chain.

## Current local result

At the M5 RC2 checkpoint:

- 119 executable behavioral tests PASS;
- 0 executable behavioral tests FAIL;
- standalone WooCommerce bundled-Core build check PASS;
- 7 PHP PDO SQLite integration tests remain environment-gated because the current PHP runtime lacks `pdo_sqlite`;
- the M4 Docker smoke gate remains CI/environment-gated because the current execution environment has no Docker.

## M5 release boundary

M5 is marked **IMPLEMENTED / RC2 COMPATIBILITY GATE**, not production-complete. Before removing the legacy compatibility path or treating the development Woo package as a production replacement, run the adapter against a real WordPress + WooCommerce test installation and representative existing V0.3.0 orders/database rows.

## V0.3.0 transient-state compatibility fix

The compatibility matrix exposed a migration edge case for legacy `tx_submitted` invoice rows. That status was reusable in V0.3.0 but is intentionally absent from the Core domain because Core submit performs verification as one application operation. Hydrating `tx_submitted` verbatim could make deterministic rejection attempt an invalid Core transition and fall into manual review.

M5 RC2 now normalizes legacy `tx_submitted` to Core `waiting_payment` during hydration. The legacy row is not rewritten merely by reading it; on the next authoritative state write it transitions normally to `verification_failed`, `manual_review`, or `paid_confirmed`. Mapper and settlement regressions cover this behavior.

## Real WordPress/WooCommerce acceptance harness

`tools/build-wordpress-acceptance-bundle.sh` produces a WordPress Playground Blueprint bundle pinned to WordPress 6.9.4, PHP 8.3, and WooCommerce 10.4.3. It installs the standalone M5 plugin build and `tests/wordpress/m5-acceptance.php`.

The real-runtime matrix covers nine persisted-state scenarios:

1. existing `waiting_payment` invoice reuse;
2. `verification_failed` retry to confirmation;
3. `tx_submitted` deterministic rejection;
4. interrupted `paid_confirmed` recovery with ledger backfill;
5. invoice-only duplicate transaction reference on another order;
6. `manual_review` provider suppression;
7. cancelled invoice replacement;
8. network-configuration drift fail-closed behavior;
9. exact retry after success without another provider call or ledger row.

GitHub Actions exposes this as `m5-real-woo-playground`. The current execution container cannot fetch/run the Playground CLI, so the repository records the gate as pending observation rather than claiming it has run locally.

