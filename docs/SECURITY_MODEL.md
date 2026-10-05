# Security Model

## Initial trust model

Crypto Payment Core is designed around non-custodial verification. The imported V0.3.0 implementation accepts a public receiver address and verifies a customer-supplied transaction hash against public chain data.

The project must not require merchant private keys or seed phrases for its base payment-verification flow.

## Security invariants carried forward from V0.3.0

- A transaction must target the configured receiver.
- A token transfer must match the configured token contract/environment.
- Amount comparison uses integer/raw token units rather than binary floating point.
- Transactions predating the invoice are rejected by the existing verifier semantics.
- A chain transaction hash cannot be consumed by multiple payments on the same chain.
- Paid/terminal orders must not be settled again.
- Verification and settlement paths use order-level locking to reduce races.
- Customer-facing errors should not leak internal/provider-sensitive detail.
- Privileged sandbox settlement is manager-only and must never be treated as production verification.

## Threats that future core work must explicitly cover

- Transaction replay across invoices.
- Wrong-chain or wrong-token confusion.
- Reorg/finality differences between chains.
- Provider partial outage or malicious/inconsistent provider data.
- Race conditions between concurrent verification requests.
- Underpayment and precision/decimal attacks.
- Webhook replay and forgery.
- API idempotency failures.
- SSRF / provider endpoint misconfiguration.
- Secret leakage in logs/configuration.
- Supply-chain compromise of dependencies and release artifacts.

## Out of scope for the initial core

- Custody of customer or merchant private keys.
- Wallet seed storage.
- Exchange/brokerage services.
- Automatic asset conversion.
- AML/KYC policy engines.

Those areas require separate security and regulatory design rather than incremental additions to the current verifier.
