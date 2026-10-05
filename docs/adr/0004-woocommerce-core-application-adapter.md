# ADR 0004 — WooCommerce becomes an application adapter

**Status:** Accepted for M5 RC1

## Context

The V0.3.0 WooCommerce plugin owns both commerce concerns and payment-domain concerns. M2/M3 extracted reusable verification and payment-domain logic, but leaving WooCommerce as an independent authority would create two competing implementations.

A direct schema/identifier rewrite would also create unnecessary migration risk for existing V0.3.0 orders.

## Decision

Use the common `PaymentApplicationService` as the primary authority for payment creation and real transaction submission whenever Core is available.

Implement Core ports over the existing WooCommerce persistence and locking contracts:

- `PaymentRepository` projects Woo orders + `sf_crypto_invoices` into Core payments;
- `TransactionRepository` projects `sf_crypto_transactions` and enforces replay ownership;
- `LockManager` delegates to the existing Woo order lock;
- `VerifierRegistry` delegates to the extracted Core chain verifier;
- `EventPublisher` writes through existing compatibility logging.

WooCommerce keeps platform-specific responsibilities such as order eligibility, rate limits, notes/meta, `payment_complete()`, and sandbox behavior.

## Compatibility rule

Do not rename or migrate V0.3.0 persistent identifiers in M5. Existing tables, gateway IDs, options, metadata keys, and public compatibility symbols remain frozen.

## Failure rule

If the Core application path is available and begins processing, do not automatically replay the legacy verification/settlement implementation after a Core-side failure. Fail closed to manual review. Legacy execution is permitted only when Core is unavailable before processing begins.

## Consequences

- WooCommerce is now structurally an adapter over the common application layer for normal create/real-chain settlement paths.
- Existing V0.3.0 persistence remains readable without an immediate data migration.
- The legacy implementation can be removed later only after real Woo compatibility validation and a versioned migration/deprecation plan.
- A failure cannot silently cause duplicate provider I/O by falling through from Core to legacy processing.
