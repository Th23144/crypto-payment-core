# Migration Strategy

## Why existing identifiers are frozen in M0

The imported plugin persists and references values such as:

- WooCommerce gateway ID `spatial_flow_crypto`.
- WordPress options such as `woocommerce_spatial_flow_crypto_settings`.
- `sf_crypto_*` database tables/options/metadata.
- `SF_Crypto_Pay_*` runtime symbols.
- Existing REST/AJAX behaviors and order notes.

Blind renaming would turn a source-code cleanup into a data migration. That would increase rollback risk and could make existing unpaid/paid orders unreadable.

## Planned migration pattern

1. Introduce new neutral interfaces/classes internally.
2. Keep existing symbols as facades calling the new implementation.
3. Add explicit migration tests against representative existing orders/database rows.
4. Introduce new identifiers only when both old and new paths can coexist.
5. Migrate persisted data with versioned migrations.
6. Deprecate old identifiers only after at least one stable compatibility release.

## Branding

Repository/project branding may become Crypto Payment Core immediately. Runtime identity migration is a separate engineering task and should not be conflated with repository naming.


## M5 application cutover

M5 performs an authority cutover without a persistence rename:

- existing Woo orders and `sf_crypto_*` rows are projected into Core domain objects;
- Core `create()` is the primary path for normal invoice/payment creation;
- Core `submit()` is the primary path for real-chain verification, replay protection, and confirmed-chain state;
- Woo writes/reads the same existing tables and `_sf_crypto_*` metadata through adapters;
- Woo alone still performs `payment_complete()` and other commerce-specific order mutation.

The legacy implementation is retained as a compatibility fallback only when Core is unavailable before processing begins. If Core starts an operation and fails internally, the request fails closed to manual review rather than replaying the legacy implementation.

The duplicated legacy execution path must not be deleted until a real WordPress/WooCommerce compatibility environment has exercised representative V0.3.0 persisted orders and rows.
