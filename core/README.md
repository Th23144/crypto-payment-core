# Platform-neutral Core

This directory contains the executable, platform-neutral payment engine extracted from the imported Spatial Flow Crypto Pay V0.3.0 WooCommerce implementation.

The Core has **no WordPress or WooCommerce dependency** and currently targets **PHP 8.1+**.

## Current modules

```text
core/
├── autoload.php
└── src/
    ├── Application/
    │   ├── PaymentApplicationService.php
    │   ├── Command/
    │   └── Result/
    ├── Chain/
    ├── Contracts/
    │   ├── Clock.php
    │   ├── EventPublisher.php
    │   ├── HttpClient.php
    │   ├── LockManager.php
    │   ├── PaymentRepository.php
    │   ├── TransactionRepository.php
    │   └── VerifierRegistry.php
    ├── Domain/
    │   ├── Event/
    │   ├── Exception/
    │   ├── Invoice/
    │   ├── Payment/
    │   └── Transaction/
    ├── Http/
    ├── Payment/
    ├── Support/
    ├── Token/
    └── Tron/
```

## Independent capabilities

- TRON Base58Check / hex address normalization.
- Large integer conversion/comparison without relying on native integer width.
- Generic token raw-unit/decimal value object and USDT formatting.
- TronGrid confirmed-event verification and transaction-info fallback.
- Receiver, token-contract, amount, transaction-age, execution-result, and provider-error classification.
- Payment, Invoice, Transaction and settlement-state domain models.
- Explicit persistence, transaction-claim, lock, clock, event, verifier-registry and HTTP ports.
- Idempotent payment creation by external commerce reference.
- Provider verification outside the payment lock, with locked preflight and locked final settlement.
- Cross-payment transaction replay protection before provider I/O and again at atomic transaction claim.
- Retryable / rejected / manual-review / confirmed transition policy.
- Full create → verify → settle execution using only in-memory adapters in tests.

## WooCommerce compatibility

The V0.3.0 persistence identifiers remain unchanged. The Woo integration now contains a compatibility mapper capable of hydrating a Core Payment aggregate from the existing order + invoice row and projecting Core state back to the legacy invoice/meta key set.

The production Woo settlement service is **not yet replaced by the new PaymentApplicationService**. That runtime cutover belongs to the later Woo adapter migration milestone after headless persistence/runtime contracts are stable.
