# M6 — Multi-chain Foundation

## Goal

Crypto Payment Core is not a TRON plugin with extra adapters. M6 turns the
single-chain extraction into a chain-family payment platform.

Target families:

1. TRON / TRC-20.
2. EVM / native + ERC-20 (Ethereum, Arbitrum, Base, Optimism, Polygon, BNB Chain, etc.).
3. Solana / native + SPL.
4. Bitcoin-family UTXO payments.

Commerce integrations (WooCommerce and future SDKs/adapters) consume the same
payment domain and must not implement blockchain parsing themselves.

## M6.0 audit findings

### Already generic

- Payment / Invoice state machine.
- Arbitrary token decimals via integer-string amounts.
- Payment repositories and headless SQLite schema.
- Provider I/O port.
- Verifier registry boundary.
- Idempotent payment creation.
- Transaction replay claim by network-specific chain code + transaction reference.
- Outbox/webhook infrastructure.

### Single-chain assumptions found and addressed

- Headless API hard-coded TRON/USDT/6 decimals → replaced by configured Asset Registry.
- API hard-coded 64-character TRON hashes → replaced by chain-family reference normalization.
- Core globally lower-cased transaction references → removed. This is required before Solana because Base58 signatures are case-sensitive.
- Runtime verifier registry contained exactly one verifier → now registers reusable chain-family verifiers.
- Payment creation did not snapshot configured token identity → new payments store an asset fingerprint so contract/network configuration drift fails closed.
- Provider failure policy used only TronGrid-specific codes → generic provider/finality retry codes added.
- EVM transfer amounts may be split across multiple logs → verifier uses arbitrary-precision decimal-string aggregation.

## M6.1 current implementation

Reusable EVM native-coin and ERC-20 verifiers now share JSON-RPC, transaction-reference, address, quantity and confirmation/finality infrastructure.

The ERC-20 verifier validates:

- configured JSON-RPC chain ID;
- transaction receipt success;
- ERC-20 Transfer event signature;
- configured token contract;
- payment receiver;
- aggregate received amount;
- invoice creation time;
- minimum confirmation/finality policy;
- provider transport/response failures.

The native verifier validates transaction hash identity, receiver, native value,
receipt success, block agreement, RPC chain ID, invoice time and confirmation policy.

The runtime can register multiple EVM networks/assets using
`CPC_EVM_ASSETS_JSON`. No EVM token contract is silently guessed: merchant
configuration is explicit and snapshotted into the payment identity. Native assets
must not define a token contract.

The headless API now uses `asset` as the canonical vocabulary. The old `token`
request/response field remains as a deprecated compatibility alias so existing
TRON clients do not break.

### EVM provider/finality hardening

- Each EVM asset may configure an ordered provider list.
- A verification uses one provider for a complete chain-view attempt; response fragments are never mixed across providers.
- Failover is restricted to provider errors, indexing lag/not-found, insufficient confirmations, wrong-provider chain ID, or reorg/inconsistent-view signals.
- Deterministic payment failures do not fail over.
- A shared block-confirmation policy owns confirmation arithmetic.
- Receipt/transaction block hashes are compared with the fetched block hash before settlement, making inconsistent/reorging views retryable rather than payable.

## M6.2 Solana implementation

The Solana family now includes:

- exact, case-sensitive Base58 transaction-signature handling;
- 32-byte Base58 address/mint validation;
- mandatory provider genesis-hash validation to prevent wrong-cluster settlement;
- ordered provider failover without mixing provider views;
- confirmed/finalized commitment policy;
- SOL native transfer verification from parsed System Program transfers;
- SPL token verification from receiver-owned pre/post token-balance deltas;
- transaction failure, invoice-time, receiver, mint, amount and slot-consistency checks;
- headless API settlement through the existing payment/replay/outbox domain.

## M6.3 Bitcoin / UTXO implementation

The Bitcoin family now includes:

- network-aware Base58Check and SegWit Bech32/Bech32m address validation;
- canonical 64-hex txid handling;
- Bitcoin Core-compatible JSON-RPC with optional Basic auth;
- explicit RPC chain identity validation;
- ordered provider failover;
- exact BTC-to-satoshi conversion at 8 decimals;
- aggregation of multiple transaction outputs paying the invoice address;
- block-hash/main-chain consistency checks;
- configurable confirmation policy and invoice-time validation;
- settlement through the same replay-protected payment domain.

## M6.4 Payment lifecycle

The common payment domain now supports opt-in lifecycle policy independent of
chain family:

- multiple independently verified/claimed transactions can aggregate toward one invoice;
- partial state exposes paid and remaining raw amounts;
- same-payment transaction replay is idempotent without another provider request;
- overpayment can be surfaced as `paid_overpaid`;
- invoices may carry an expiry timestamp;
- late on-chain funds are still claimed to prevent replay, then enter
  `late_payment` unless the merchant explicitly accepts late settlement;
- legacy Woo/single-payment behavior remains the default because all lifecycle
  options are opt-in.

## M6.5 Receiving-address inventory

The headless runtime now supports merchant-provided public-address inventory.
A payment may omit `receiver_address`; the runtime then atomically assigns one
available address scoped to the exact chain/asset. Assigned addresses are never
automatically recycled, including after expiry, because late chain activity would
otherwise be ambiguous.

This is deliberately non-custodial: the inventory stores public receiving
addresses only. Private keys, seeds and signing are not accepted.

## Still intentionally incomplete

- Audited EVM network/token presets.
- Address allocation/derivation strategy for merchants.
- Reorg handling and chain-specific finality beyond the current confirmation policy.
- Refund/payout/signing: still outside the non-custodial receive/verify scope.

These are M6 work, not deferred product ideas.
