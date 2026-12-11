# V0.1.0 Developer Preview — acceptance and handoff

Date: 2026-12-11. Status: scoped, public, fixture-only development source checkpoint. No production support or release tag is asserted.

## Scope and provenance

- Previous public main code: `bc7d95574ac6c83defbd10ecbbacf97555b40752`.
- Tested preview commit: [e989e43](https://github.com/Th23144/crypto-payment-core/commit/e989e43436dbd90aa993c36c79121a253667f1a5).
- Tested Git tree: `25dae7970919500a70c5b3da9478b93b823bc43e`.
- A documentation-only follow-up records the acceptance; executable code and workflow files remain identical to the tested source.
- The scoped preview includes the existing platform-neutral Core, configured multi-chain verifier foundations, headless API, SQLite persistence, quotes, checkout, and WooCommerce compatibility adapter. It incorporates the independent runtime concurrency repairs, not the experimental watcher/automatic settlement implementation.

## Executed acceptance

- [PHP CI: seven jobs](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130402) — PHP 8.1/8.3 regressions, M4 Docker smoke, WordPress/WooCommerce compatibility, syntax and reproducible development artifact.
- [MySQL/MariaDB concurrency: two jobs](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130362) — verified legacy and Core plugin activation, real independent process locks/races, and no-funds staging preparation.
- [V0.3.0 real upgrade: one job](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130361) — historical plugin/database compatibility.

All three workflows completed successfully, ten jobs in total. The two PHP jobs each emitted ALL TEST SUITES PASSED, WEBHOOK LEASE CONCURRENCY PASSED and WEBHOOK LEASE BOUNDARIES PASSED; concurrent migration and second-failure 60-second backoff assertions passed. The M4 job emitted M4 DOCKER SMOKE PASSED. Both database jobs emitted ACTIVATION_OK for Woo and the historical gateway, LEGACY_BOOTSTRAP_OK, CORE_BOOTSTRAP_OK, CPC_TRON_STAGING_PREPARE_GATE=PASS and CPC_MYSQL_CONCURRENCY_GATE=PASS. These are fixture/compatibility tests, not positive live-chain payment or production security acceptance.

Earlier main run [48866991517](https://github.com/Th23144/crypto-payment-core/actions/runs/48866991517) failed at legacy initialization. First scoped candidate [369cce5](https://github.com/Th23144/crypto-payment-core/commit/369cce55d1d30cffa9082336db2ef7173ed0b937) passed PHP CI/upgrade but failed database activation. The final harness explicitly checks the original ZIP and all 15 file hashes, activates the exact plugin entrypoints via WordPress, and requires the original and replacement plugins to load in fresh processes. It retains the original concurrency and staging checks.

## Evaluation

Use a fresh disposable clone, Docker Compose v2 and the fixture-only smoke stack in the [root README](../README.md). For reproducibility, check out the tested commit above. Run `bash tools/test.sh` with PHP 8.1 or 8.3 + PDO SQLite, Node.js, Python 3, Git and ZIP tools. The build artifacts in CI are development artifacts, not a supported merchant upgrade.

## Safety and remaining gates

- Do not use real funds, production merchant databases or internet-facing deployment as part of preview evaluation.
- The experimental stack [PR #12–#19 and #21](https://github.com/Th23144/crypto-payment-core/pull/21) remains separate. The Woo expiry/context fix, complete watch-only/finality review, autonomous settlement and merchant-specific address attribution must be reconciled and independently accepted before any production promotion. Issue #20 remains open.
- HTTP delivery is at-least-once. Leases fence stale updates and normal overlapping workers but cannot prevent every duplicate after crashes, delayed responses or process suspension. Receiver idempotency is mandatory.
- No private-key custody, automatic refund or real-funds transaction is introduced by this checkpoint.
- The targeted filename review of 269 tracked blobs and pattern screening of 12 configuration/workflow files at the tested commit found no matching common private-key/token patterns in those files. Synthetic test credentials, sample environment configuration and the historical test archive are expected. This is not a complete source/history/archive secret scan or independent penetration test.
- Production deployment hardening, full Git history/third-party dependency review, private vulnerability reporting setup, live-chain and physical wallet acceptance, merchant isolation, and sustained maintenance remain unverified.
- No usage, adoption, marketplace certification or guaranteed maintenance is claimed. The project remains open for study and contributions, with feature work paused.

## History retention

The integration and repair branches, draft PRs, prior evidence and Apache-2.0 license remain intact. The scope of the preview deliberately excludes unfinished experimental functions; it does not erase their history.
