# Contributing

The project is in compatibility-first extraction. Changes should be small, reviewable, and backed by tests where behavior changes or moves.

## Principles

- Do not break persisted V0.3.0 order/payment data.
- Do not add custody/private-key requirements to the core payment-verification path.
- Prefer integer/raw token arithmetic for on-chain amounts.
- Separate chain/provider parsing from commerce-platform state changes.
- Preserve idempotency and replay protection.
- Do not mix a branding rename with a behavior migration.
- Add fixtures for external provider payloads; tests should not depend on live provider availability.

## Pull requests

A change should explain:

1. the compatibility boundary it touches;
2. expected state-transition changes, if any;
3. new failure modes;
4. tests added or updated;
5. migration/rollback impact.

Run `./tools/verify-import.sh` before submitting changes that touch the imported WooCommerce integration.
