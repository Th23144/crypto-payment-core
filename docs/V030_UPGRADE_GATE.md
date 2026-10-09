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

**Fixture blocker:** the ZIP currently in GitHub is a truncated 13,984-byte
copy, not the verified original 61,253-byte ZIP. The original contains **15**
files, not 14. The new builder intentionally rejects this mismatch. Do not
claim that the upgrade gate passed until the fixture is replaced and the
full old-plugin → file-overwrite → new-request test passes.

**Implementation:** `tests/wordpress/v030-real-upgrade.php` provides separate
before/after acceptance stages; `tools/build-v030-real-upgrade-bundle.sh`
verifies the historical ZIP and all 15 files, builds the current reproducible
Woo package, then assembles the Playground blueprint;
`tools/run-v030-real-upgrade.sh` executes it. A separate GitHub workflow
`.github/workflows/v030-real-upgrade.yml` supports manual dispatch and also automatically starts when the
historical ZIP path is restored. Full push/PR enforcement follows a green run. The existing 7-job CI is unchanged.

This gate is not complete until it runs automatically in CI against the pinned
WordPress/WooCommerce versions and passes on the final repository HEAD.

### Restoring the original fixture

The incomplete GitHub ZIP has been deleted. Restore the original verified
`spatial-flow-crypto-pay-trial-v0.3.0.zip` into
`tests/fixtures/legacy/` via GitHub Upload files. The original zip is 61,253
bytes, SHA-256 `d7227f52ddd4f1949b1860348b56a956f47723f3d64d5c052f34a2c1ab58fdb9`.
A push adding this exact path automatically triggers
`.github/workflows/v030-real-upgrade.yml`, which performs the byte-level and
15-file provenance checks before installing the old plugin. If that CI run
fails on an actual runtime stage, investigate the log; do not simply waive
the gate or adjust the baseline fixtures to satisfy assertions.
