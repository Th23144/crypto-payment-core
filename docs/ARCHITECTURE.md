# Architecture

## Current migration architecture

```text
                     Platform-neutral Core

     +--------------------------------------------------+
     |          PaymentApplicationService               |
     |                                                  |
     |  Payment -> Invoice -> Transaction               |
     |      |        |          |                       |
     |      +--------+----------+                       |
     |               |                                  |
     |     explicit state transitions                   |
     +---------------+----------------------------------+
                     |
       +-------------+-------------+-------------------+
       |             |             |                   |
 PaymentRepository  LockManager  VerifierRegistry  EventPublisher
       |                           |
       |                           v
       |                    ChainVerifier
       |                           |
       |                      TRON/TronGrid
       |
 TransactionRepository
 (atomic chain+tx claim)

               WooCommerce compatibility layer

 Woo order + legacy invoice row
              |
              v
 SF_Crypto_Pay_Domain_Mapper
              |
              +--> Core Payment aggregate
              |
              +--> legacy persistence projection

 Core application service is the primary path for normal Woo creation and real-chain settlement.
 Legacy V0.3.0 execution remains only as a compatibility fallback when Core is unavailable before processing begins.
```

## Concurrency boundary

Blockchain/provider I/O MUST NOT execute while the payment/order lock is held.

The application service uses a three-phase shape:

1. **Locked preflight** — authoritative payment state and known duplicate transaction check.
2. **Unlocked verification** — provider/network request through `ChainVerifier`.
3. **Locked settlement** — reload authoritative state, re-check duplicate ownership, atomically claim transaction, apply domain transition, persist and emit event.

This preserves the V0.3.0 safety property while making it platform-neutral.

## Architectural rules

1. Core must not import or call WordPress/WooCommerce globals.
2. A chain adapter must not mutate commerce-platform order state directly.
3. A commerce adapter must not parse raw blockchain payloads directly.
4. Payment state transitions must be explicit and testable.
5. External provider responses must be normalized before reaching domain settlement logic.
6. Idempotency and duplicate-transaction protection are core requirements, not UI behavior.
7. Transaction uniqueness is defined by `chain + transaction hash` and must be enforced atomically by persistence adapters.
8. Network verification runs outside persistence/advisory locks.
9. Secrets/private keys remain out of scope for the initial non-custodial model.
10. Backward compatibility is maintained through adapters/projections rather than permanent Core coupling.


## M5 WooCommerce adapter authority

The M5 adapter implements Core ports over the existing WooCommerce persistence contracts rather than introducing a parallel Woo-specific payment domain.

```text
Woo order / request
       |
       v
Woo adapter concerns
(order eligibility, rate limit, notes/meta)
       |
       v
PaymentApplicationService
   | create() / submit()
   |
   +--> PaymentRepository ------> Woo order + sf_crypto_invoices
   +--> TransactionRepository --> sf_crypto_transactions
   +--> LockManager ------------> existing Woo order lock
   +--> VerifierRegistry -------> Core TRON/USDT verifier
   +--> EventPublisher ---------> compatibility log
       |
       v
Core confirmed payment
       |
       v
Woo adapter calls payment_complete()
```

The Core application layer owns common payment creation/idempotency, provider verification, duplicate transaction ownership, and payment/invoice state transitions. WooCommerce remains authoritative only for Woo order semantics.

If Core is available and begins processing, a later Core/persistence failure fails closed to manual review and **must not** fall through to the legacy verifier. This prevents duplicate provider I/O and conflicting dual-path writes.

## M4 headless runtime

The first self-hosted runtime lives under `runtime/` and is additive to the WooCommerce compatibility integration.

```text
External application
        |
        v
Headless HTTP API
  - Bearer auth
  - Idempotency-Key
        |
        v
PaymentApplicationService
        |
   +----+--------------------+
   |                         |
SQLite repositories     VerifierRegistry
   |                         |
   |                      TRON/USDT
   |                         |
   +--> transactional        +--> TronGrid/provider I/O
        outbox                    (outside payment lock)
        |
        v
Webhook worker --> merchant endpoint
```

For the SQLite runtime, Core critical sections use a cross-process file lock and a database transaction. The blockchain provider call occurs between the preflight and settlement critical sections, so slow network I/O never holds the payment lock.
