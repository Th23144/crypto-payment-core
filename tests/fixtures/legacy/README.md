# Historical V0.3.0 Upgrade Fixture

This directory must contain the exact user-supplied V0.3.0 archive:

`spatial-flow-crypto-pay-trial-v0.3.0.zip`

Expected archive size: **61,253 bytes**.  
Expected SHA-256: `d7227f52ddd4f1949b1860348b56a956f47723f3d64d5c052f34a2c1ab58fdb9`.  
Expected regular-file count: **15**.  
File-level hash manifest: `../../../BASELINE_V0.3.0_FILES.sha256`.

The previously committed 13,984-byte archive was incomplete and removed.
Do not use reconstructed or simulated V0.3.0 fixtures as substitutes.

To restore: upload the exact original user-provided ZIP to this directory,
keeping the basename above unchanged. The acceptance builder immediately
checks both archive-level SHA-256 and all 15 extracted-file SHA-256 hashes.

The fixture is test-only. It is not a distribution or production plugin package.
