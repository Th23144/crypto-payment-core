#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BUNDLE="$(bash "$ROOT/tools/build-v030-real-upgrade-bundle.sh" | tail -n 1)"
WORKDIR="$(mktemp -d)"
trap 'rm -rf "$WORKDIR"' EXIT

cd "$WORKDIR"
mkdir results
status=0
npx --yes @wp-playground/cli@3.1.19 run-blueprint \
  --wp=6.9.4 --php=8.3 \
  --blueprint="$BUNDLE" \
  --blueprint-may-read-adjacent-files \
  --mount-dir "$WORKDIR/results" /acceptance-results || status=$?
python3 - "$WORKDIR/results" <<'PY'
import json, sys
from pathlib import Path
for stage in ('before', 'after'):
    with (Path(sys.argv[1]) / ('v030-' + stage + '.json')).open(encoding='utf-8') as f:
        result = json.load(f)
    print('CPC_V030_' + stage.upper() + '=' + json.dumps(result, separators=(',', ':')))
    assert result['ok'] and result['stage'] == 'real-v030-' + stage
PY
exit "$status"
