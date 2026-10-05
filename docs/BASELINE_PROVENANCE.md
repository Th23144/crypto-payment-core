# Baseline Provenance

The extraction started from the user-supplied archive **Spatial Flow Crypto Pay Trial V0.3.0**.

The original archive is not duplicated inside this repository. Its source SHA-256 is recorded in `BASELINE_SOURCE.sha256`, and the original extracted file hashes are recorded in `BASELINE_V0.3.0_FILES.sha256`.

The working WooCommerce integration is no longer byte-identical to that baseline because the Core compatibility bridge and Core routing have now been added. Current integration hashes are recorded in `CURRENT_WOO_INTEGRATION_FILES.sha256` at this checkpoint.

Behavioral compatibility is enforced by regression and legacy/Core conformance suites rather than by pretending the migrated adapter is still the untouched source snapshot.
