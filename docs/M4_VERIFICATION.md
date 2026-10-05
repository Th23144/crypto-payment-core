# M4 Verification Record

## Scope

Headless self-hosted runtime around the platform-neutral payment Core.

## Implemented surfaces

- REST API: create payment, read payment, submit transaction.
- Bearer API-key authentication.
- Mandatory creation idempotency keys with conflict detection.
- TRON/USDT-only M4 asset gate.
- SQLite/WAL repositories for payments and transaction ownership.
- Durable idempotency records.
- Cross-process file lock + SQLite transaction critical sections.
- Transactional webhook outbox.
- Signed webhook worker with retry/backoff.
- Docker Compose packaging.
- Liveness/readiness endpoints.
- Structured request logging.
- OpenAPI 3.1 contract.

## Current execution result

`./tools/test.sh` in the current container:

- 112 executable behavioral tests passed.
- 0 executable tests failed.
- standalone WooCommerce build-resolution check passed.
- 3 real-network tests passed against local HTTP fixture servers, including signed webhook failure/retry/recovery.
- 6 SQLite-engine/schema shadow tests passed using Python's native SQLite implementation.
- 7 PHP PDO SQLite integration tests were skipped because this container's PHP build exposes PDO but no PDO drivers and has no `pdo_sqlite` module.

The PHP PDO SQLite tests are not waived: GitHub Actions is configured with `pdo_sqlite`, and `runtime/tests/sqlite.php` verifies durable payment state, durable transaction claims, outbox persistence, idempotency persistence, repository reconstruction, and transaction rollback when event persistence fails. In addition, `docker-compose.smoke.yml` and the `m4-docker-smoke` workflow job boot the production-shaped stack and execute a real HTTP/SQLite/webhook smoke path.

## M4 release-candidate gate

Do not label the milestone production-ready until:

1. CI executes `runtime/tests/sqlite.php` with all 7 tests passing.
2. CI builds the Docker image successfully.
3. `m4-docker-smoke` completes the real HTTP create/replay/settle/reload flow against the fixture Tron provider.
4. The smoke webhook receiver verifies HMAC signatures and proves intentional failure, persisted retry scheduling, and successful recovery.

The current execution environment cannot run Docker, so these final production-shaped checks remain a CI release gate rather than an unverified local claim.

This verification record intentionally distinguishes code completion from environment-dependent execution proof.
