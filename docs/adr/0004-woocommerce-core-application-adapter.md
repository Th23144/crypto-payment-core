# ADR 0004 — WooCommerce becomes an application adapter

**Status:** Implemented — M5 complete

## Context

The V0.3.0 WooCommerce plugin owns both commerce concerns and payment-domain concerns. M2/M3 extracted reusable verification and payment-domain logic, but leaving WooCommerce as an independent authority would create two competing implementations.

A direct schema/identifier rewrite would also create unnecessary migration risk for existing V0.3.0 orders.

## Decision

Use the common `PaymentApplicationService` as the sole payment-domain authority for Woo payment creation and real transaction submission.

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

Do not replay or fall through to a second verification/settlement implementation after a Core-side failure. Fail closed to manual review. After the real Woo compatibility gate passed, the legacy real-chain execution fallback was removed entirely.

## Consequences

- WooCommerce is now structurally an adapter over the common application layer for normal create/real-chain settlement paths.
- Existing V0.3.0 persistence remains readable without an immediate data migration.
- The duplicated legacy verifier/invoice/real-chain settlement implementation was removed after the real Woo compatibility matrix passed; compatibility persists through adapters, projections, and thin facade symbols.
- A failure cannot silently cause duplicate provider I/O through Core-to-legacy fallback because no second real-chain payment engine remains.
