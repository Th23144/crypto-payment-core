# Real MySQL / MariaDB multi-process payment concurrency acceptance

**Status:** Passed on 2026-10-10. First fully green two-database CI matrix:
https://github.com/Th23144/crypto-payment-core/actions/runs/38037265669

This gate closes the real-database and real-server-advisory-lock gap left by the
WordPress Playground SQLite historical-upgrade matrix. Unlike the Playground
legacy SQL shim, **no SQL lock statements are intercepted or simulated here**.

## Pinned acceptance environment

- WordPress 6.9.4 + WooCommerce 10.4.3 + PHP 8.3, installed with WP-CLI.
- Isolated GitHub Actions service containers:
  - **MySQL 8.0.46** (image `mysql:8.0`).
  - **MariaDB 11.4.13** (image `mariadb:11.4`).
- Historical V0.3.0 ZIP `tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip`,
  verified against `BASELINE_SOURCE.sha256` before installation.
- Same physical WP/MySQL database retained when the old plugin is updated to
  the current reproducible Core-powered WooCommerce build.
- Each concurrent worker is a separate PHP CLI process with its **own mysqli
  database connection**; synchronization uses filesystem start/ready/release
  barriers rather than fake database responses.
- Test receiver, email, gateway option values and TronGrid response payloads
  are deterministic CI fixtures; no merchant private keys or live funds.

## Assertions per database

**Original untouched V0.3.0 plugin: 9 checks**

1. Four real distinct Woo orders can be created.
2. No new Core bridge is accidentally loaded in the old plugin.
3. A second process fails closed while the original process owns an order lock.
4. MySQL/MariaDB server enforces the named-lock timeout.
5. An unrelated order is not blocked.
6. A `RELEASE_LOCK` frees the actual named lock.
7. Another connection can reacquire the released lock.
8. Nested reentrancy and callback-exception `finally` cleanup work.
9. Killing the lock holder releases its server-owned lock on disconnect.

**Current Core-powered WooCommerce plugin: 13 checks**

- All the corresponding real-database order/lock checks after plugin upgrade.
- Three concurrent PHP workers create/reuse **one invoice** for the same order;
  precisely one of the three reports newly created.
- Two separate Woo orders with pre-created invoices submit the **same**
  deterministic TronGrid transaction hash concurrently; exactly one settles.
- The actual `sf_crypto_transactions` `unique_chain_tx` index is present;
  one transaction-claim row exists, belonging to the one successfully paid Woo
  order, and the competing order remains unpaid.

**Total: 44 successful assertions across MySQL and MariaDB.**

## Automation and entry points

- Workflow: `.github/workflows/mysql-concurrency.yml`
- Database/WP installer: `tools/run-mysql-concurrency.sh`
- Independent PHP worker: `tests/mysql/concurrency-worker.php`
- Coordinator and race barriers: `tests/mysql/validate-concurrency.py`

The workflow is automatically run on all pushes and pull requests, with manual
dispatch also available. It runs independently of the 7-job PHP CI suite and
the V0.3.0 historical SQLite Playground upgrade gate.

## Explicit limitations

- A green CI result proves **the exercised races** and actual server locking
  semantics on these pinned versions, not a mathematical guarantee for all
  possible production interleavings.
- The TronGrid HTTP fixture does not send or receive funds.
- No cross-region failover, long-lived merchant traffic, high-volume soak
  testing, or production backup/restore is exercised.
- Wallet device testing and positive live-network payments remain separate
  pre-production gates.
