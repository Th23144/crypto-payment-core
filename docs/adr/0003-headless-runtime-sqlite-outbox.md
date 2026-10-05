# ADR 0003 — Headless runtime uses SQLite + transactional outbox for the first self-hosted milestone

## Status

Accepted for M4.

## Context

The first headless runtime must be simple enough to self-host, must not depend on WordPress, and must preserve the Core rule that slow blockchain-provider calls do not execute while a payment lock is held. It also needs durable transaction replay protection and webhook delivery that survives process restarts.

## Decision

M4 uses SQLite in WAL mode as the default persistence implementation. A scoped cross-process file lock is combined with a SQLite transaction for each Core critical section. Provider verification remains outside the lock/transaction, while final transaction claiming, payment persistence, and outbox-event persistence happen inside the settlement critical section.

Webhook publication uses a transactional outbox table. A separate worker delivers events with HMAC-SHA256 signatures and exponential retry backoff.

The HTTP layer requires a Bearer API key by default and an `Idempotency-Key` for payment creation. M4 only exposes TRON / USDT-TRC20.

## Consequences

- A single-node self-hosted deployment has few operational dependencies.
- Exact transaction replay remains protected by a unique `(chain_code, tx_hash)` database key.
- A process crash after provider verification but before settlement is recoverable by resubmitting the same transaction hash.
- Webhook receiver downtime does not lose payment events.
- SQLite is not the final answer for every scale/topology. A PostgreSQL adapter can be added later behind the existing repository/lock boundaries.
- Multi-node deployments require a distributed locking/persistence strategy and are explicitly outside the M4 guarantee.
