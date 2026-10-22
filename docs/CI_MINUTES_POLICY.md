# CI minutes / private-repository budget policy

Status: **PROPOSED in PR** until GitHub Actions has actually executed successfully.
Account usage in October 2026: the 2,000-minute personal GitHub Free
private-repository Actions allowance was exhausted. The account's measured
Actions usage was dominated by this repository; the usage dollar estimate was
fully offset and was **not** itself an unpaid invoice.

## Design principles

1. **Never remove payment-safety checks to claim a green build.** Core syntax,
   platform-neutral payment tests, Woo settlement guards, database concurrency,
   real upgrade acceptance, persistent invoice tests and plugin reproducibility
   remain in their original harnesses. This change modifies when they run,
   not their assertions, production code, chain verification or database contents.
2. **Feature-branch push triggers do not run heavy CI.** Open or update a pull
   request to start the review/verification jobs. A PR revision cancels
   unfinished, superseded jobs of the SAME workflow and PR. Main branch
   executions and manually dispatched runs are never cancelled automatically.
3. **PHP CI on PRs/manual dispatch:** existing PHP 8.1/8.3 full regression,
   syntax lint, M4 Docker, real Woo Playground and reproducible artifact
   jobs remain available and automatically execute for code PRs. On *main*
   only PHP 8.1/8.3 lint and focused Core/service/settlement smoke run,
   instead of repeating all heavy tasks right after a reviewed merge.
4. **Path-scoped heavyweight PR gates:** real MySQL/MariaDB cross-process
   concurrency on relevant Core/Woo/runtime/lock changes; real V0.3.0 upgrade
   on Core/Woo/build/upgrade changes; mainnet and testnet persistent staging
   only when their script/fixture/deployment workflows are edited.
   All heavy workflows retain `workflow_dispatch` for manual selection.
5. **No live funds:** GitHub CI is synthetic or no-funds integration; a passing
   CI run is not actual merchant-authorized Nile/Shasta/mainnet transfer evidence.
   Never import original paid Nile/Shasta snapshots into disposable CI jobs.
6. **Docs-only PRs:** PHP CI ignores Markdown/docs-only changes. Path-scoped
   workflows likewise skip unrelated changes. On repositories with branch
   protection requiring a skipped check, update the protection policy so a
   skipped job does not deadlock a documentation-only PR; do NOT bypass checks
   required for production/security changes.

## Actual workflow triggers after this change

| Workflow | Feature branch push | Pull request | Main push | Manual dispatch |
| --- | --- | --- | --- | --- |
| PHP CI | No | Full existing suite (except docs-only) | Fast lint + Core/service/settlement | Full suite |
| MySQL/MariaDB Payment Concurrency | No | Relevant code paths only | No | Both databases |
| V0.3.0 Real Upgrade Acceptance | No | Relevant Core/Woo/upgrade code only | No | Full legacy migration |
| Persistent TRON Staging - No Funds | No | Relevant staging files only | No | Full no-funds test |
| Isolated TRON Nile Shasta - No Funds | No | Relevant testnet files only | No | Full no-funds test |
| TRON Mainnet Read-Only Verification | No | No | Only when script/workflow changed | Public hash validation |

## Required merge discipline

- For payment verification, settlement, invoice, chain provider or concurrency
  changes, require genuinely executed PASS in relevant PR jobs; do not merge
  because GitHub reports **failed to start** (billing budget is not a code test).
- Re-run applicable previously skipped heavy checks manually when a PR spans
  multiple areas or risk is uncertain. Matrix paths are a cost control, NOT a
  guarantee that a cross-cutting code change cannot affect another subsystem.
- Confirm the PHP 8.1 **and** 8.3 results; inspect true action steps and logs,
  not only badge colors or a GitHub combined commit status.
- For each release candidate, dispatch or otherwise verify all important
  full-system jobs (M4 Docker, M5 Woo, byte-for-byte plugin artifact,
  MySQL+MariaDB concurrency, legacy upgrade, persistent staging).
- With no free minutes available, leave the PR open/unmerged. GitHub Actions
  resumes only when monthly allowances renew or a controlled budget is added.
  Do not automatically purchase minutes or update billing.
- Public GitHub repository visibility / self-hosted runners have different
  billing/security properties; do not change repo visibility to save minutes.

## Expected savings and limitations

Likely savings come from eliminating duplicate feature-branch `push` events,
not rerunning heavy jobs on main, avoiding expensive irrelevant suite runs,
and cancelling outdated PR revisions. **No numeric saving is claimed yet**:
record baseline/action runtime and billed minutes after the next successful
billing-cycle run to measure real differences. A single expensive, changed
PR can still consume substantial runtime; this policy is not an SLA.

## Existing pending PRs

- [PR #8](https://github.com/Th23144/crypto-payment-core/pull/8):
  testnet graceful stop 30-second fix.
- [PR #9](https://github.com/Th23144/crypto-payment-core/pull/9):
  Nile/Shasta Core negative regression matrix.

The prior CI startup failures on both should be re-evaluated after budget
recovery, not treated as PHP/DB execution failures. PRs must be brought up to
date with the CI configuration and re-run the appropriate suites before merge.
