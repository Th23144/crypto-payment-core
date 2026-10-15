# Issue #6 — isolated Nile and Shasta TEST TOKEN acceptance

**Status (2026-10-15 UTC): no-funds testnet engineering CI PASS**
([post-merge Docker run #38689914398](https://github.com/Th23144/crypto-payment-core/actions/runs/38689914398)).
**Neither testnet has yet had a merchant-authorized transfer. Mainnet Issue #3 remains OPEN.**

This is deliberately **not** `deploy/tron-staging`. The original live-mainnet
`tools/tron-staging.sh`, `tests/live/woo-tron-payment.php`, database,
stored acceptance record and local backup are untouched.

## Deployment boundaries

- `bash tools/tron-testnet.sh init nile` creates the isolated
  `cpc-tron-nile-staging` Compose project, with its own MariaDB/WordPress
  volumes and credentials `deploy/tron-testnet/.env.nile.local`.
- `bash tools/tron-testnet.sh stop nile` stops **only Nile** and preserves its volumes.
- `bash tools/tron-testnet.sh init shasta` independently creates
  `cpc-tron-shasta-staging` with `.env.shasta.local`.
- The launcher refuses to start one testnet while the other is running,
  conserving memory on the existing Windows 11 Docker Desktop host.
- The operator's 2026-10-15 no-funds report observed Nile's first WordPress stop
  at exit 137 (OOMKilled=false, inherited StopTimeout=1s; full root cause unproven).
  After a manual 30-second stop retry on the same persisted volumes, both
  containers exited 0. The **testnet-only** launcher now uses
  `docker compose stop --timeout 30` and CI checks both testnet services exit
  0 without OOM. No mainnet launcher or existing Docker engine settings change.
- Both are built from `deploy/tron-staging/Dockerfile` but get their own
  WP 6.9.4, Woo 10.4.3, MariaDB 11.4, network and named volumes.
- No host ports are published. CLI-only WordPress, not a web storefront.
- **Do not** run `docker compose down -v`, `docker volume prune` or
  Docker Desktop factory reset. Do not run any testnet commands inside
  the original mainnet Staging directory until the operator separately
  approves using a new checkout with the reviewed Issue #6 code.

## Prerequisites (before touching the local host)

Use a separate clean checkout of the reviewed/merged code in Ubuntu WSL2
(or a directory dedicated to testnet), preserving the prior mainnet checkout.
Ensure Docker's existing unrelated/production projects are untouched and
the shared host has sufficient free memory. Git, PHP >=8.1, Python 3, Bash,
OpenSSL and Docker Compose are used by the existing reproducible plugin build.

**Zero-funds-only smoke test (no wallet needed):**

```bash
bash tools/tron-testnet.sh init nile
bash tools/tron-testnet.sh status nile
bash tools/tron-testnet.sh stop nile
bash tools/tron-testnet.sh init shasta
bash tools/tron-testnet.sh status shasta
bash tools/tron-testnet.sh stop shasta
```

Healthy empty environments return `CPC_TRON_TESTNET_STATUS=no_invoice`.
Do **not** run `prepare` until the owner is present and has confirmed the
correct testnet contract, test-TRX transaction resources and a dedicated
receiving wallet.

## Real testnet payments — owner-controlled, no real USDT

Official faucet instructions: https://developers.tron.network/docs/getting-testnet-tokens-on-tron

The Woo plugin already supports `tron_network_mode=nile|shasta`. This
acceptance tests **real blocks on those testnets**. The simulated Woo
`sandbox_mode` must stay **disabled**. A free faucet token is not mainnet
USDT and cannot prove mainnet value settlement.

On the selected testnet, independently confirm an operator-controlled public
receiver and a **real testnet USDT contract** for the faucet tokens actually
held in the sending wallet. Do not infer the contract just because its
symbol says USDT: third-party tokens may impersonate that symbol. The
gateway's Nile default candidate is `TXYZopYRdj2D9XRtbG411XZZ3kM5VkAeBf`;
verify this against the faucet and **current testnet explorer** before
using it. Shasta has no default contract; you must supply a verified one.
The program separately uses a read-only `decimals()` and `symbol()`
on-chain constant-contract query and refuses tokens unless precision = 6
and symbol = USDT. It does not establish the issuer's authenticity.

**Single-window Nile example** (replace BOTH placeholder addresses):

```bash
bash tools/tron-testnet.sh init nile
bash tools/tron-testnet.sh prepare nile YOUR_NILE_PUBLIC_RECEIVER VERIFIED_NILE_USDT_CONTRACT 1.00
bash tools/tron-testnet.sh preflight nile VERIFIED_NILE_USDT_CONTRACT
# Wallet owner personally authorizes the *testnet* USDT transfer AFTER preflight.
# Never send actual Mainnet tokens or provide private keys.
bash tools/tron-testnet.sh settle nile VERIFIED_NILE_USDT_CONTRACT CONFIRMED_NILE_TRANSACTION_HASH
bash tools/tron-testnet.sh status nile
```

Then `stop nile` and repeat independently with `init shasta`,
`prepare shasta`, `preflight shasta`, `settle shasta`.
Do not use a hash from one testnet against the other. Invoice validity
begins at `prepare` and expires after 60 minutes. `preflight` requires at
least 15 minutes remaining and does not extend expiry. Do not use a prior
transfer or transfer after invoice expiry.

Every live testnet acceptance needs evidence of the verified contract,
chain code `TRON_NILE` / `TRON_SHASTA`, original invoice time and receiver,
actual confirmed event, Woo paid status, one ledger claim, and idempotent
same-hash replay. These commands never send money/sign/broadcast.

**Secrets:** retain keys/seed phrases only in operator-owned wallets.
Do not upload credentials or backup archives to GitHub/ChatGPT. Store only
redacted chain receipts. Both testnets may experience faucet or RPC outages.
A provider failure is not a successful payment.

## What CI does and does not prove

The `tron-testnet-staging.yml` job initializes both independent
network projects **sequentially** and rejects a mainnet selector or mainnet
USDT contract before an invoice. It then installs the explicitly named
**CI-only** `tests/fixtures/ci-testnet-contract-only.php` into each
ephemeral WordPress MU-plugin directory. This fixture fabricates **only**
`decimals()` / `symbol()` read-only contract metadata and is never
packaged into the Woo plugin or operator staging. This allows CI to
create genuine (unpaid) Woo invoices, check Nile pre-send gate and
configuration-drift rejection, restart/persist the Nile invoice, and check
independently-scoped Shasta creation. **No confirmed token Transfer events are
mocked or claimed as a successful payment.**

CI intentionally **does not** claim actual Nile/Shasta token transfers,
verified testnet contract authenticity, positive paid Woo orders or
restorable backups. These remain manual/operator-dependent acceptance gates
in [Issue #6](https://github.com/Th23144/crypto-payment-core/issues/6).

Never close mainnet [Issue #3](https://github.com/Th23144/crypto-payment-core/issues/3)
based on any testnet success.
