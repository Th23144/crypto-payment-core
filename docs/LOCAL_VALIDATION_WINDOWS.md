# Windows 11: isolated local regression acceptance (no funds)

**Status:** test harness supplied; not an actual PASS until run on the user's
Windows computer or a trusted CI runner. This does NOT require GitHub Actions
minutes, change the remote repository, connect a merchant wallet or touch the
Nile/Shasta historical paid databases.

## Prerequisites

- Docker Desktop running with the **Linux containers / WSL 2** engine.
- GitHub Desktop with the PRIVATE repository cloned as a separate test copy.
- The selected local branch MUST be:
  `integration/crypto-core-e2e-validation-20261024`.
- Internet is required ONLY while building the Docker images for the first
  time (official Node 22/PHP 8.3 or 8.1 and Debian package installation).
  The test containers themselves have **network_mode: none**.

## One command (PowerShell in the cloned repository root)

```powershell
docker compose -f docker-compose.local-validation.yml run --build --rm php83
```

Run the PHP 8.1 matrix only **after** 8.3 is understood:

```powershell
docker compose -f docker-compose.local-validation.yml run --build --rm php81
```

Output is stored on your Windows computer in
`local-validation-results/php-8.3.log` (and `php-8.1.log`).
A FAIL status means a real local test failed or a prerequisite is broken;
read the first failing suite in the log. Unlike the old test runner, missing
PDO SQLite is a hard failure, not a fake green SKIP.

### Isolation and boundaries

- The repository is mounted READ-ONLY at `/input`.
- Only the selected Git branch's **committed contents** are freshly cloned
  into container-local `/work/repository`. This intentionally excludes
  untracked `.env` files, staging databases, wallets and backups.
- Container outbound and inbound networking is disabled; no API keys or
  RPC calls to public blockchains, production stores or WordPress installs.
- The existing `tools/test.sh` executes syntax linting, Core/Woo mocked
  regressions, the watch/discovery/verification/settlement in-memory SQLite
  tests and local build artifact checks.
- **NOT YET covered** by this Docker runner: `docker-compose.smoke.yml`
  multiserver smoke, real MySQL/MariaDB race tests, live-network read-only
  chain data, WordPress Playground or original V0.3.0 real-upgrade
  acceptance. Those remain separate release gates.
- Do not enable the experimental atomic settlement service or deploy any
  artifacts from this test to production. Do not use actual merchant secrets.

### When reporting a failure

Provide the exit marker `LOCAL_REGRESSION_RESULT`, the first `FAIL`
section from `php-8.3.log`, and `LOCAL_VALIDATION_COMMIT`.
Sensitive data must be redacted. The test harness makes no assertion that
the entire PR #12–#19 stack is safe before the later real integration gates.
