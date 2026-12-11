#!/usr/bin/env bash
set -euo pipefail

# /input is the user's selected repository (read-only bind mount).
# Clone only tracked/committed files to a completely disposable container FS.
# Never copy untracked .env, secrets, staging DB, wallet data or local backups.
SOURCE=/input
TARGET=/work/repository
EXPECTED_BRANCH=integration/crypto-core-e2e-validation-20261024
VERSION="${CPC_VALIDATION_PHP:-unknown}"
REPORT="/results/php-${VERSION}.log"
if [[ ! -d "$SOURCE/.git" && ! -f "$SOURCE/.git" ]]; then
  echo "FAIL: mount /input must be a Git checkout, not an extracted ZIP." >&2
  exit 2
fi

git config --global --add safe.directory "$SOURCE"
current_branch="$(git -C "$SOURCE" symbolic-ref --quiet --short HEAD || true)"
if [[ "$current_branch" != "$EXPECTED_BRANCH" ]]; then
  echo "FAIL: local checkout must be on branch $EXPECTED_BRANCH (found '$current_branch')." >&2
  exit 2
fi

git clone --quiet --no-local --single-branch --branch "$EXPECTED_BRANCH" "$SOURCE" "$TARGET"
cd "$TARGET"
head="$(git rev-parse HEAD)"
echo "LOCAL_VALIDATION_BRANCH=$EXPECTED_BRANCH"
echo "LOCAL_VALIDATION_COMMIT=$head"
echo "LOCAL_VALIDATION_PHP=$VERSION"

# Repository test.sh does not run an online WordPress Playground or real MySQL
# migration. Container networking is disabled in the Compose service.
php -r 'if (!extension_loaded("pdo_sqlite")) {fwrite(STDERR,"pdo_sqlite missing\n");exit(3);} echo "LOCAL_SQLITE_EXTENSION=READY\n";'
node --version
php --version | head -n 1

# Preserve the COMPLETE output and propagate the original failing exit code.
# Never turn a skipped or failed suite into a successful process exit.
set +e
bash ./tools/test.sh > "$REPORT" 2>&1
status=$?
set -e
echo
echo "========== Local regression log (last 120 lines) =========="
tail -n 120 "$REPORT"
echo "==========================================================="
echo "LOCAL_VALIDATION_REPORT=$REPORT"
if (( status == 0 )); then
  echo "LOCAL_REGRESSION_RESULT=PASS"
else
  echo "LOCAL_REGRESSION_RESULT=FAIL (exit=$status)"
fi
exit "$status"
