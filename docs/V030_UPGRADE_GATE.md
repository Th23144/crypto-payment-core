# V0.3.0 real upgrade acceptance contract

**Baseline archive:** `tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip`  
**SHA-256:** `d7227f52ddd4f1949b1860348b56a956f47723f3d64d5c052f34a2c1ab58fdb9`

The existing M5 WordPress Playground matrix proves that the current adapter can
consume representative V0.3.0-shaped persistence. It does **not** prove a real
plugin file upgrade from an installation that actually ran V0.3.0.

The real upgrade gate must therefore execute three isolated stages in one
WordPress/WooCommerce environment.

## Stage 1 — original V0.3.0

Install and activate the exact pinned archive, then use the V0.3.0 services
themselves to create:

- gateway settings with non-default values;
- the crypto payment page and workspace epoch;
- one waiting-payment order/invoice;
- one verification-failed order/invoice produced by a deterministic provider
  mismatch;
- one successfully paid order/invoice plus its transaction-claim row;
- legacy log rows and Woo order metadata produced by those operations.

The stage must prove the migrated Core application is absent and the vendored
Core directory does not exist, so the test cannot accidentally start from the
current plugin.

## Stage 2 — file replacement

Build the current Woo adapter with the existing reproducible build pipeline and
replace the active plugin files with that artifact without deleting WordPress
options, orders, posts, invoice rows, transaction rows, or logs.

This models an in-place plugin update rather than a fresh database.

## Stage 3 — current build verification

On the next WordPress request, require all of the following:

- the current Core bridge and vendored Core load successfully;
- reproducible build provenance is present;
- gateway settings are unchanged;
- crypto payment page ID/post are preserved;
- workspace epoch is unchanged;
- legacy invoice/transaction/log rows remain present;
- the old waiting invoice is reused, not replaced;
- the old verification-failed invoice can retry to a successful payment;
- the old paid order remains paid and an exact transaction retry is
  provider-idempotent;
- the original transaction claim remains unique;
- a brand-new post-upgrade order can create a new invoice successfully.

The baseline ZIP and both hash manifests are evidence inputs to the gate. A test
must fail immediately if the historical fixture no longer matches the recorded
archive or extracted-file hashes.

**Passed in GitHub Actions:** [real V0.3.0 upgrade run #37946153616](https://github.com/Th23144/crypto-payment-core/actions/runs/37946153616).
The validated ZIP is 61,253 bytes with 15 original files, and both SHA-256
manifest checks passed before the original plugin was installed.

**Implementation:** `tests/wordpress/v030-real-upgrade.php` drives the
before/after assertions; `tools/build-v030-real-upgrade-bundle.sh` validates
fixture provenance, builds the reproducible current Woo plugin, and stages
the Playground blueprint; `tools/run-v030-real-upgrade.sh` executes it.
The independent `.github/workflows/v030-real-upgrade.yml` runs on every
push and pull request, and can also be manually dispatched. The existing
7-job core/M4/M5/reproducibility CI remains separate.

**Environment limitation:** The historical plugin calls MySQL
`GET_LOCK`/`RELEASE_LOCK`. WordPress Playground runs SQLite, so the harness
emulates only these two SQL calls in-process for its legacy stage; it does not
modify the archived plugin and does not establish production MySQL concurrency
correctness. The TronGrid HTTP fixture is deterministic rather than a real
on-chain transfer.

This gate is not complete until it runs automatically in CI against the pinned
WordPress/WooCommerce versions and passes on the final repository HEAD.

### Historical ZIP restoration

The previously committed incomplete archive was replaced on 2026-10-09 by
the exact verified user-supplied original. Future CI verifies archive bytes
and all 15 extracted file hashes, failing closed if this provenance drifts.
