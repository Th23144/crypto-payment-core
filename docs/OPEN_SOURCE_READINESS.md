# Open-source Readiness Checkpoint

**2026-12-11 public snapshot note:** The following is a historical October checkpoint, not a current release approval. The repository is public, but feature development is paused and the scoped worker-lease and SQLite fixes have been incorporated into the Developer Preview; broader experimental integration remains unmerged. See [current project status](../PROJECT_STATUS.md) for the exact baseline and outstanding acceptance gates. The historical sensitive-string review is not a complete audit of all Git history or branches.
Updated: 2026-10-04

This repository is structured as a standalone open-source payment-infrastructure project. **M4 and M5 engineering gates are complete, but the project is not yet declared production-ready.** Passing architecture/compatibility CI is necessary; it is not a substitute for release hardening and live-network validation.

## Completed at this checkpoint

- Spatial Flow Crypto Pay Trial V0.3.0 remains the compatibility/provenance baseline.
- Platform-neutral Core now contains TRON/TRC-20, EVM native/ERC-20, Solana native/SPL, and Bitcoin/UTXO verification families without WordPress/WooCommerce runtime dependencies.
- Platform-neutral payment domain and `PaymentApplicationService` exclusively own create, verify, replay protection, and settlement-state behavior.
- Headless REST runtime exists with Bearer auth, idempotent payment creation, SQLite adapters, durable webhook outbox, HMAC signing, Docker packaging, health/readiness probes, structured logging, and OpenAPI.
- M4 PHP PDO SQLite integration tests and the production-shaped Docker / HTTP / SQLite / webhook smoke gate pass in GitHub Actions.
- M5 WooCommerce real-chain execution is Core-only; the duplicated legacy verifier, invoice-creation path, and real-chain settlement engine have been removed.
- V0.3.0 tables, metadata, gateway/options, routes, migration semantics, and compatibility function symbols remain stable through adapters/facades.
- The pinned WordPress 6.9.4 + WooCommerce 10.4.3 acceptance matrix passes all nine representative V0.3.0 migration scenarios after legacy removal.
- The Woo adapter requires PHP 8.1+ and is syntax-tested on PHP 8.1 and 8.3.
- PHP 8.3 executes 129 behavioral tests with 0 failures; PHP 8.1/8.3 Core/regression jobs are green.
- A Core-only architecture guard prevents the removed legacy verifier/settlement fallbacks from being reintroduced.
- Standalone WooCommerce bundled-Core build-resolution verification passes.
- Headless lifecycle supports opt-in partial/multi-transaction aggregation, expiry/late/overpayment handling, automated expiry sweeping, and merchant-provided public receiving-address inventory without private-key custody.
- GitHub Actions CI, security policy, contribution policy, Apache-2.0 license, architecture decisions, roadmap, and migration policy are present.
- Sensitive-string review found no embedded merchant private key, seed phrase, production credential, or checked-in `.env`/key material. Public chain constants and synthetic fixtures are expected and non-secret.

## Deliberately not done yet

- The Woo development build has not been promoted as a production replacement for an existing V0.3.0 installation.
- A versioned, reproducible release artifact and documented upgrade package have not yet been cut.
- The Core-only release candidate still needs one final positive live-network TRON/USDT end-to-end validation; CI provider tests are deterministic local-network fixtures, not a live-mainnet substitute.
- A focused pre-release security review has not yet been completed after the Core-only cutover.
- Persistent `SF_` symbols, WordPress options, database tables, gateway ID, metadata keys, and legacy routes have intentionally not been renamed.
- EVM, Solana, and Bitcoin families are implemented behind deterministic provider contracts and CI fixtures; they have not yet all completed live-network release-candidate validation.
- No private-key custody or wallet signing is implemented.
- The public repository/product brand is still a working name pending final naming/trademark/repository collision review.

## Next release gates

1. Produce a versioned/reproducible Core + Woo development release artifact and document the V0.3.0 upgrade/rollback procedure.
2. Validate one positive live-network TRON/USDT payment through the exact Core-only release candidate.
3. Perform a focused security review of locking, replay protection, transaction ownership, persistence transitions, webhook signing, secrets/configuration, and Woo adapter boundaries.
4. Validate each enabled chain family against its exact release candidate and complete focused security review before production promotion.
