# Baseline Provenance

The extraction started from the user-supplied archive **Spatial Flow Crypto Pay Trial V0.3.0**.

The original archive is now pinned in the repository as the read-only upgrade-test fixture
`tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip`.

Its SHA-256 is:

`d7227f52ddd4f1949b1860348b56a956f47723f3d64d5c052f34a2c1ab58fdb9`

That value matches `BASELINE_SOURCE.sha256`. The 14 extracted files were also
re-hashed against `BASELINE_V0.3.0_FILES.sha256`; every file matched the
original import manifest.

The working WooCommerce integration is no longer byte-identical to that baseline
because the Core compatibility bridge and Core routing have now been added.
Current integration hashes are recorded in
`CURRENT_WOO_INTEGRATION_FILES.sha256` at the relevant checkpoint.

The pinned ZIP is not an install recommendation or release artifact. It exists
only so upgrade tests can start from the exact historical plugin that created
the original WordPress/WooCommerce persistence contract.

Behavioral compatibility is enforced by regression and legacy/Core conformance
suites. A true two-stage WordPress upgrade gate remains distinct from the current
M5 migration matrix: it must first run the pinned V0.3.0 plugin to create real
legacy state, then replace the plugin files with the current reproducible build
and validate state preservation plus continued payment operation.
