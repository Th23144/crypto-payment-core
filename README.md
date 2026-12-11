# Crypto Payment Core

An Apache-2.0-licensed, non-custodial crypto payment development project. It extracts reusable payment and transaction-verification logic from a historical WooCommerce gateway into a platform-neutral PHP Core, with a separate self-hosted HTTP runtime.

**Status: V0.1.0 Developer Preview source checkpoint; not a production release.** Feature development is paused after scoped integration and automated acceptance. This repository is available for learning, evaluation, and independent review; it is not a hosted payment service. No claim of production security, merchant adoption, or guaranteed ongoing maintenance is made.

## What is available

| Component | Scope |
| --- | --- |
| [Core](core/) | Payment/invoice state, exact token amounts, transaction verification and replay protection behind platform-neutral interfaces. |
| Chain adapters | TRON/TRC-20, configured EVM native/ERC-20, Solana SOL/SPL and Bitcoin/UTXO verification foundations. |
| [Headless runtime](runtime/) | REST API, SQLite/WAL persistence, idempotency, quote engine, public receiving-address inventory, checkout sessions, local QR generation and signed webhook outbox. |
| [WooCommerce adapter](integrations/woocommerce/) | Core-backed commerce integration preserving the historical V0.3.0 persistence contracts. |
| [Tests](tests/) and [runtime tests](runtime/tests/) | Deterministic provider fixtures, domain and persistence checks, compatibility harnesses, and reproducible development-artifact tooling. |

TRON/USDT is the default runtime asset; other families require explicit network and provider configuration. Implemented adapters are not equivalent to a live-network-certified payment product. The normal verification design does not require private keys, seed phrases, or custody of merchant funds.

## Try a local fixture-only evaluation

Use a disposable clone and Docker Compose v2. The following stack uses a local mock TRON provider and a synthetic webhook receiver; it does not require a wallet, a live transfer, or a production API key. Image builds may download public dependencies.

```bash
git clone https://github.com/Th23144/crypto-payment-core.git
cd crypto-payment-core
docker compose -p cpc-public-demo -f docker-compose.smoke.yml up --build --abort-on-container-exit --exit-code-from smoke-runner
# Remove only this disposable demo project and its test volume:
docker compose -p cpc-public-demo -f docker-compose.smoke.yml down -v
```

Choose a different unused Compose project name if that name already exists on your machine. Do not run the demo against an existing merchant database. The synthetic credentials in the smoke file are test-only.

For source regression on a disposable Unix-like checkout with PHP 8.1+ (including PDO SQLite), Node.js, Python 3, Git and ZIP tools:

```bash
bash tools/test.sh
```

The normal runtime Compose configuration is for development, not a hardened public deployment. Do not expose it to the internet or connect a live wallet merely to try this project.

## Status and verification

The [Developer Preview acceptance record](docs/DEVELOPER_PREVIEW.md) identifies the exact source and limitations. On 2026-12-11, ten GitHub Actions jobs passed for [e989e43](https://github.com/Th23144/crypto-payment-core/commit/e989e43436dbd90aa993c36c79121a253667f1a5). This source checkpoint includes SQLite writer-reservation and rollback hardening, fenced Webhook leases, concurrent legacy migration and retry-state protection, and the corresponding regression tests. Documentation-only changes follow that tested commit.

- [PHP CI: seven jobs](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130402) — PHP 8.1/8.3 regressions, M4 Docker smoke, WordPress/WooCommerce compatibility, syntax and reproducible development artifact.
- [MySQL/MariaDB concurrency: two jobs](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130362) — verified legacy and Core plugin activation, real independent process locks/races, and no-funds staging preparation.
- [V0.3.0 real upgrade: one job](https://github.com/Th23144/crypto-payment-core/actions/runs/48869130361) — historical plugin/database compatibility.

The broader [integration PR #21](https://github.com/Th23144/crypto-payment-core/pull/21) remains draft and unmerged. The experimental watcher, independent finality review and automatic-settlement stack are preserved separately, not incorporated into this preview. This is a source snapshot for fixture-only evaluation, not a tagged production release. Merchant isolation, independent live-network/finality validation and comprehensive security review remain open. Webhook consumers must authenticate signatures and deduplicate event IDs.

See [Project status](PROJECT_STATUS.md) and [Issue #20](https://github.com/Th23144/crypto-payment-core/issues/20).

## Documentation

- [Architecture](docs/ARCHITECTURE.md) and [runtime API (OpenAPI)](runtime/openapi.yaml)
- [Runtime configuration](runtime/README.md) and [multi-chain foundations](docs/M6_MULTICHAIN_FOUNDATION.md)
- [Baseline provenance](docs/BASELINE_PROVENANCE.md), [migration policy](docs/MIGRATION_STRATEGY.md) and [roadmap](docs/ROADMAP.md)
- [Security policy](SECURITY.md) and [contribution guidelines](CONTRIBUTING.md)

## License

[Apache License 2.0](LICENSE). Existing third-party attribution and license notices remain applicable.
