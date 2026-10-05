# ADR 0002 — Payment domain and provider-I/O locking boundary

**Status:** Accepted

## Context

The V0.3.0 WooCommerce implementation already protected settlement with an order-scoped advisory lock and intentionally performed TronGrid network I/O outside that lock. Extracting settlement into a reusable Core must preserve this property across future runtimes and databases.

## Decision

The platform-neutral payment application service uses three phases:

1. acquire a payment lock for authoritative preflight and known duplicate checks;
2. release the lock before invoking the chain verifier/provider;
3. reacquire the payment lock for authoritative state reload, duplicate re-check, atomic transaction claim, state transition and persistence.

Transaction repositories must enforce atomic uniqueness for `(chain_code, transaction_hash)`.

## Consequences

- Slow or degraded blockchain providers cannot hold the payment lock for the duration of network I/O.
- Duplicate transaction races remain protected at final claim time.
- Persistence adapters must provide a real uniqueness guarantee rather than relying only on an application-level lookup.
- A provider response is never sufficient by itself; final settlement always rechecks current payment state under the lock.
