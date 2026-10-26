#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUNDLE="$($ROOT/tools/build-wordpress-acceptance-bundle.sh | tail -n 1)"
WORKDIR="$(mktemp -d)"
trap 'rm -rf "$WORKDIR"' EXIT

cd "$WORKDIR"
mkdir results
# Pinned because this command shape is part of the M5 release gate. Updating
# Playground should be an explicit dependency change, not CI drift.
# CLI 3.1.19 resolves its startup download from --wp before compiling the
# Blueprint, so preferredVersions alone can still download "latest".
status=0
npx --yes @wp-playground/cli@3.1.19 run-blueprint --wp=6.9.4 --php=8.3 \
  --blueprint="$BUNDLE" --blueprint-may-read-adjacent-files \
  --mount-dir "$WORKDIR/results" /acceptance-results || status=$?
# run-blueprint suppresses successful PHP stdout. Read the actual test result
# through an explicit disposable mount rather than treating "Done" as evidence.
python3 - "$WORKDIR/results/m5.json" <<'PY'
import json, sys
with open(sys.argv[1], encoding='utf-8') as f:
    result = json.load(f)
print('M5_WOO_ACCEPTANCE=' + json.dumps(result, separators=(',', ':')))
assert result['ok'] and result['failed'] == 0
assert result['passed'] == len(result['results']) and all(r['ok'] for r in result['results'])
PY
exit "$status"
