# Baseline Provenance

The extraction started from the user-supplied archive **Spatial Flow Crypto Pay Trial V0.3.0**.

The **exact original historical archive** is pinned in the repository at:
`tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip`.

- Original ZIP size: **61,253 bytes**.
- ZIP SHA-256: `d7227f52ddd4f1949b1860348b56a956f47723f3d64d5c052f34a2c1ab58fdb9`.
- Exactly **15** regular plugin files; all file hashes match `BASELINE_V0.3.0_FILES.sha256`.
- The ZIP itself matches `BASELINE_SOURCE.sha256`.
- A previously committed truncated 13,984-byte archive was removed and replaced with this exact file on 2026-10-09. Do not treat that older revision as a valid upgrade fixture.

The real upgrade bundle builder verifies both the complete ZIP hash and all 15
extracted-file hashes before installing any plugin.

The working WooCommerce integration is no longer byte-identical to the baseline:
the Core compatibility bridge and Core routing have been added. Historical
plugin bytes remain untouched inside the archived fixture. Current integration
hashes are recorded in `CURRENT_WOO_INTEGRATION_FILES.sha256` at the relevant
checkpoint.

This fixture is **test-only**: it is not an install recommendation or release
artifact.

**Verified real upgrade acceptance:** GitHub Actions run
https://github.com/Th23144/crypto-payment-core/actions/runs/37946153616
successfully installed V0.3.0, created legacy state using its actual plugin
services, replaced plugin files without resetting the database, and validated
continued operation through the new Core-backed adapter.

WordPress Playground uses SQLite. The original V0.3.0 plugin uses MySQL
`GET_LOCK`/`RELEASE_LOCK`; the test harness emulates exactly those two
advisory calls for single-process acceptance without changing the original
plugin files. This does not verify MySQL multi-process lock behavior or a live
chain payment.
