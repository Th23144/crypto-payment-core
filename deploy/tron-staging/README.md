# Persistent isolated TRON/WooCommerce staging (NO FUNDS by default)

This directory contains a dedicated **operator-managed** WordPress 6.9.4,
WooCommerce 10.4.3, PHP 8.3, and MariaDB 11.4 test environment. It is
**not** the existing Spatial Flow WordPress website and **not** an internet
payment storefront. No network ports are published.

The named MariaDB and WordPress filesystem volumes survive container restarts
and `tools/tron-staging.sh stop`. Never run `docker compose down -v`,
`docker volume prune` or delete the generated `.env.local` while a
real-money acceptance invoice is pending.

## Verified automated deployment

- GitHub CI: https://github.com/Th23144/crypto-payment-core/actions/runs/38062164529
- The CI action started actual Docker MariaDB + WordPress containers, installed
  WooCommerce and current Core adapter, prepared a **dummy-address, no-funds**
  invoice, stopped/restarted containers, and compared the exact original
  invoice ID/order/status before/after. **PASS**.
- CI's hosted runner is discarded after the job. This is a **reproducibility
  proof**, not a persistent live deployment. You still need to run the script
  in a separate operator-controlled persistent Linux Docker runtime (which may
  be isolated Ubuntu/WSL2 on Windows 11) for the real transfer.

## Requirements

- A **dedicated Linux Docker runtime** (independent VPS or isolated WSL2/Docker
  Compose on Windows 11), not your live website or existing LocalWP installation.
- Docker Engine and Docker Compose v2.
- Git, Bash, PHP CLI >=8.1, Python 3, OpenSSL (host prerequisites for the
  deterministic Woo plugin build and launcher).
- Docker host outbound HTTPS access to WordPress.org, GitHub (WP-CLI bootstrap),
  and TronGrid. Inbound ports are **not** required and are not exposed.
- Enough storage for two named volumes and WordPress/WooCommerce runtime;
  back up the volumes if the host itself is not trustworthy.

The implementation intentionally installs only an operator-accessible
command-line WordPress instance, not a public checkout UI.

## Windows 11 local operator setup (WSL2 + Docker Desktop)

**Operator target selected:** an existing Windows 11 workstation with adequate
capacity. This path is a Linux Docker runtime hosted under **WSL2**, not an
attempt to run the Bash launcher as native PowerShell. The automated Docker
acceptance above is verified on GitHub's Linux runner; **this workstation's
actual WSL2/Docker connectivity was operator-reported as verified on
2026-10-13; the GitHub CI cannot independently inspect the local host**.

First, on Windows PowerShell run these **read-only diagnostics** (do not
install, uninstall, prune, reset, or restart existing services as part of the
inspection):

```powershell
wsl --version
wsl -l -v
docker --version
docker compose version
docker ps --format "table {{.Names}}\t{{.Status}}\t{{.Ports}}"
docker compose ls --all
```

If WSL2, Docker Desktop, or a Linux distribution are missing, follow current
official Microsoft/Docker guidance *after inspecting the system*:
- https://learn.microsoft.com/windows/wsl/install
- https://docs.docker.com/desktop/setup/install/windows-install/
- https://docs.docker.com/desktop/features/wsl/

For this launcher, run **Ubuntu inside WSL2**, use Docker Desktop's Linux
containers + WSL integration for that Ubuntu distribution, and verify
`docker info --format '{{.OSType}}'` returns `linux`. Avoid installing a
second Docker Engine inside Ubuntu alongside Docker Desktop. The CLI launcher
also needs Git, PHP CLI >= 8.1, Python 3, Bash and OpenSSL inside Ubuntu;
install only prerequisites actually missing.

Keep the repository under the Ubuntu Linux filesystem (for example
`~/crypto-payment-core`) rather than copying an existing LocalWP website or
mounting its data; use the authenticated private repository checkout.
**Do not publish access tokens, passwords, or keys in screenshots or issues.**
Existing Windows local sites and their databases must remain outside the
Compose project.

Before `init`, check `docker compose ls --all`: do not initialize this
recipe if an unrelated existing project is already named
`cpc-tron-live-staging`. The Compose file uses a fixed project name and
separate named volumes; do **not** execute `docker compose down -v`,
`docker volume prune`, or Docker Desktop factory reset on a shared machine.

Run all `bash tools/tron-staging.sh ...` commands from the **Ubuntu WSL2
terminal**. The stack exposes **no host ports**; `status` reports the Woo
invoice using WP-CLI. Windows shutdown or Docker Desktop exit stops the
containers but does not intentionally erase their volumes; recheck `status`
after Docker Desktop restarts. Persisted data still requires normal disk
backups—named volumes alone are not a backup.

Complete only `init` and `status` before the operator explicitly supplies
a wallet-owned **public** receiver and approves the separate live acceptance.
Never use an example/CI address for funds.

## Independent, non-destructive local backup (before real funds)

The local operator's 2026-10-13 acceptance report confirmed the Windows 11
Ubuntu WSL2 deployment and restart/recreation persistence, but **did not
verify backup/restore**. Use the new script below **from the same Ubuntu
checkout**, after synchronizing its source from reviewed GitHub main:

```bash
bash tools/tron-staging.sh status
bash tools/tron-staging-backup.sh backup
```

By default the archive is stored in
`~/cpc-tron-staging-backups/staging-<UTC timestamp>-<pid>/`
**outside the Git repository**, with a mode-0700 backup root. It contains:
- `database.sql`: single-transaction MariaDB logical export
  of the dedicated `cpc_tron_staging` database.
- `wordpress.tar.gz`: this Compose project's WordPress volume,
  including installed plugin files and WP content.
- `staging.env`: the original, **secret**, project-local
  staging environment/passwords required to restore connectivity.
- `metadata.txt` and `checksums.sha256`.

The command refuses non-staging Compose labels, an incorrect database name,
a non-staging WordPress environment, published host ports, or a destination
within the Git repository. It does not stop containers, delete volumes,
modify orders, or touch LocalWP/other Compose projects.

Copy the path printed after `CPC_STAGING_BACKUP_CREATED=` into:

```bash
bash tools/tron-staging-backup.sh verify '/exact/path/from/backup/output'
```

**What PASS means:** all four protected files match their SHA-256 manifests;
the WordPress tar archive can be read and contains `wp-load.php`; the SQL
export has table definitions. **It does NOT prove the SQL can be imported, a
complete application restore, or a whole-PC disaster recovery**. For a true
restore test, use a separate disposable database/stack with a separate Compose
project, subject to resource and operator approval. Do not restore onto the
active staging site or a production/LocalWP database.

**Secret-data policy:** the backup contains WordPress/database credentials.
Keep it on trusted local storage with restricted permissions. **Never upload
the archive, SQL, environment file, or raw snapshot to GitHub, ChatGPT,
screenshots or public storage.** Record only redacted metadata and whether
the checks passed. For off-device retention use an operator-managed, encrypted
backup destination; a single copy on the same Windows disk does not protect
against host/disk failure.

Important payment rule: this is a **pre-invoice infrastructure backup**.
Once a real invoice is created, never roll back to a pre-invoice backup to
claim or re-date a payment. Only the original invoice/database, with immutable
timestamps and chain evidence, may be used for live settlement.


## Operator commands (after cloning this repo onto that dedicated host)

```bash
cd crypto-payment-core
bash tools/tron-staging.sh init
bash tools/tron-staging.sh status
```

The first run generates unique local DB, root and WP admin passwords at
`deploy/tron-staging/.env.local`. The file is ignored by `.gitignore`.
It installs WordPress/ WooCommerce/current reproducible Core-backed Woo plugin
and sets the WP environment to **staging**, timezone to **UTC**.

**No real invoice should be prepared until the merchant public receiving
address has been verified as controlled by the wallet owner.** The address
must be a TRON mainnet public Base58Check `T...` address; never share its
private key, seed phrase or recovery material.

Once ready to control a small real payment and confirmation window:

```bash
bash tools/tron-staging.sh prepare TRON_PUBLIC_RECEIVER_ADDRESS 1.00
```

That creates a **real Woo order + invoice** in this dedicated persistent
database, anchored to the actual server time. Check the returned recipient,
amount, invoice ID and expiry. The allowance is 0.01–5.00 USDT; 1.00 USDT
is the default example, not a mandatory amount.

**Mandatory: immediately before using a wallet, perform the read-only pre-send gate:**

```bash
bash tools/tron-staging.sh preflight
```

It refuses a missing/paid/altered invoice, changed receiver/amount, sandbox or
non-mainnet gateway configuration, existing invoice ledger claim, or an invoice
with less than **15 minutes remaining**. The returned `pre_send_gate_pass`
must show the same order, invoice, receiver, amount, UTC creation and expiry
as `prepare`. This check does not contact, prove ownership of, or operate
your wallet. **Independently verify that the displayed public receiver belongs
to you and that your sending wallet is on TRON mainnet.** Do not send if the
result is absent or anything has changed. Re-run the gate immediately before
the manual transfer; the 60-minute invoice timer is not paused by this gate.

**Only after that gate passes**, from an operator-owned sending wallet, authorize a genuine
small **mainnet USDT-TRC20** transfer to the exact printed public receiver.
The script neither signs nor submits the transfer. TRON transaction fees and
irreversible sending risks apply. Do not send to the dummy CI address.

After the tx is confirmed and while the invoice remains eligible:

```bash
bash tools/tron-staging.sh settle CONFIRMED_64_HEX_TX_HASH
bash tools/tron-staging.sh status
```

The receipt tool performs **a read-only Core verifier preflight before Woo
settlement**, including requiring the actual chain block time to be at/after
invoice creation. Only then does the production Core Woo application re-verify,
claim the transaction, transition the invoice and mark Woo paid. It checks
ledger uniqueness and exact-hash replay idempotency.

When not actively testing:

```bash
bash tools/tron-staging.sh stop
```

This preserves named database and WP volumes. You can run `init` again on
the **same host, same repository working directory** to restart, retaining
the previously created invoice.

## Safety and limits

- Never run `prepare` against your live Spatial Flow WordPress database.
- Never send money until a **new invoice has actually been created** on the
  long-lived operator-hosted staging site.
- Never send money to a dummy CI or documentation receiver address.
- In the current implementation the 60-minute invoice period begins at
  `prepare`; choose a fresh window when ready. If expired, do not transfer
  funds for that invoice; inspect state and consult Issue #3 before resetting.
- The script stores one acceptance record per staging DB; do not silently
  erase, recreate or overwrite that record to force an artificial PASS.
- The script is **not** a wallet, payment broadcaster, persistent hosted
  service, or a production deployment guide. It requires an operator-managed
  host. A provider/API error is a non-success result, not permission to
  fabricate a tx or backdate an invoice.
- The Core's 5-minute legacy invoice-time tolerance remains a runtime
  compatibility policy, but this staging test deliberately requires
  **on-chain block time >= original invoice time before any payment write**.
- Read-only live TronGrid proof previously passed; actual merchant-funded
  WooCommerce settlement is tracked as an **open** Issue #3:
  https://github.com/Th23144/crypto-payment-core/issues/3

See `docs/TRON_MAINNET_LIVE_GATE.md` for the complete test evidence policy.

## Verified pre-settlement negative-only checks

The private staging CI also tests two intentionally fabricated **negative**
provider fixtures, strictly to ensure they cannot settle an order:

- A transfer with a block timestamp **60 seconds before** the real invoice.
- A transfer with a block timestamp **2 hours after** the invoice was created,
  outside its configured 60-minute validity period.

The production Core compatibility verifier normally accepts a five-minute
pre-invoice grace period, but the merchant-funded test harness must reject
before any settlement write. The CI verifies unchanged Woo order/invoice
state and zero transaction-claim rows.

Green GitHub Actions evidence:
https://github.com/Th23144/crypto-payment-core/actions/runs/38062647854

These simulated *negative-only* responses do not stand in for the still
pending genuine live merchant payment to a long-lived staging invoice.
