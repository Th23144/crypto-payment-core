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
if not isinstance(result, dict) or result.get('ok') is not True or result.get('failed') != 0:
    raise SystemExit('FAIL: M5 Woo acceptance reported a failed or invalid result')
results = result.get('results')
if (not isinstance(results, list) or len(results) != 10
        or result.get('passed') != 10
        or not all(isinstance(row, dict) and row.get('ok') is True for row in results)):
    raise SystemExit('FAIL: M5 Woo acceptance incomplete: expected 10 successful scenarios')
PY
exit "$status"
