# Baseline Provenance

The extraction started from the user-supplied archive **Spatial Flow Crypto Pay Trial V0.3.0**.

**Provenance correction (2026-10-09): the committed archive is NOT the verified original.**
`tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip`
currently contains only **13,984 bytes**, whereas the user-supplied historical
ZIP contains **61,253 bytes** with SHA-256
`d7227f52ddd4f1949b1860348b56a956f47723f3d64d5c052f34a2c1ab58fdb9`.
The original archive contains **15** regular files (plus directory entries).
All 15 original file hashes match `BASELINE_V0.3.0_FILES.sha256`.

The original archive is available from the current conversation attachment, but
the repository copy needs to be replaced with those exact bytes. Never silently
use the truncated copy or claim the original source ZIP has been pinned correctly.

The real upgrade bundle builder now refuses to run unless both the **ZIP-level**
and **15 file-level** checks pass, using `BASELINE_SOURCE.sha256` and
`BASELINE_V0.3.0_FILES.sha256`.

The working WooCommerce integration is no longer byte-identical to that baseline
because the Core compatibility bridge and Core routing have now been added.
Current integration hashes are recorded in
`CURRENT_WOO_INTEGRATION_FILES.sha256` at the relevant checkpoint.

Once repaired, the pinned ZIP is not an install recommendation or release artifact. It exists
only so upgrade tests can start from the exact historical plugin that created
the original WordPress/WooCommerce persistence contract.

Behavioral compatibility is enforced by regression and legacy/Core conformance
suites. A true two-stage WordPress upgrade gate remains distinct from the current
M5 migration matrix: it must first run the pinned V0.3.0 plugin to create real
legacy state, then replace the plugin files with the current reproducible build
and validate state preservation plus continued payment operation.
