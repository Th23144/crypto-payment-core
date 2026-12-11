#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
FIXTURE="$ROOT/tests/fixtures/legacy/spatial-flow-crypto-pay-trial-v0.3.0.zip"
EXPECTED="$(awk 'NR==1{print $1}' "$ROOT/BASELINE_SOURCE.sha256")"
BUNDLE="$ROOT/dist/v030-real-upgrade"
PLUGIN_ZIP="$ROOT/dist/spatial-flow-crypto-pay-core-migration-dev.zip"

if [[ ! -f "$FIXTURE" ]]; then
  printf 'Missing pinned original V0.3.0 archive: %s\n' "$FIXTURE" >&2
  exit 1
fi
actual="$(sha256sum "$FIXTURE" | cut -d ' ' -f1)"
if [[ "$actual" != "$EXPECTED" ]]; then
  printf 'Original V0.3.0 archive is INVALID. Expected SHA256 %s, got %s; do not run an invented upgrade test.\n' "$EXPECTED" "$actual" >&2
  exit 1
fi
unzip -tqq "$FIXTURE"
verify_dir="$(mktemp -d)"
trap 'rm -rf "$verify_dir"' EXIT
unzip -q "$FIXTURE" -d "$verify_dir"
(
  cd "$verify_dir/spatial-flow-crypto-pay"
  sha256sum -c "$ROOT/BASELINE_V0.3.0_FILES.sha256"
)
count="$(find "$verify_dir/spatial-flow-crypto-pay" -type f | wc -l | tr -d ' ')"
if [[ "$count" != 15 ]]; then
  printf 'Historical V0.3.0 file count mismatch: expected 15, got %s\n' "$count" >&2
  exit 1
fi

"$ROOT/tools/build-woocommerce-plugin.sh" >/dev/null
rm -rf "$BUNDLE"
mkdir -p "$BUNDLE"
cp "$FIXTURE" "$BUNDLE/original-v030.zip"
cp "$PLUGIN_ZIP" "$BUNDLE/current-woo.zip"
mkdir -p "$BUNDLE/cpc-v030-real-upgrade"
cp "$ROOT/tests/wordpress/v030-real-upgrade.php" \
  "$BUNDLE/cpc-v030-real-upgrade/cpc-v030-real-upgrade.php"
(
  cd "$BUNDLE"
  zip -qr acceptance-harness.zip cpc-v030-real-upgrade
)
rm -rf "$BUNDLE/cpc-v030-real-upgrade"

python3 - "$BUNDLE/blueprint.json" <<'PY'
import json
import sys
from pathlib import Path

def install(path):
    return {
        "step": "installPlugin",
        "pluginData": {"resource": "bundled", "path": "/" + path},
        "options": {"activate": True},
    }

def stage(which):
    return {
        "step": "runPHP",
        "code": (
            "<?php require_once '/wordpress/wp-load.php'; "
            "$result=CPC_V030_Upgrade_Acceptance::" + which + "(); "
            "if (file_put_contents('/acceptance-results/v030-" + which + ".json', wp_json_encode($result)) === false) "
            "throw new Exception('Could not persist V0.3.0 acceptance evidence'); "
            "echo 'CPC_V030_" + which.upper() + "=' . wp_json_encode($result) . PHP_EOL; "
            "if (empty($result['ok'])) throw new Exception('V0.3.0 " + which + " failed');"
        )
    }

blueprint = {
    "$schema": "https://playground.wordpress.net/blueprint-schema.json",
    "preferredVersions": {"php": "8.3", "wp": "6.9.4"},
    "features": {"networking": True},
    "steps": [
        {
            "step": "installPlugin",
            "pluginData": {
                "resource": "url",
                "url": "https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip",
            },
            "options": {"activate": True},
        },
        install("original-v030.zip"),
        install("acceptance-harness.zip"),
        stage("before"),
        {
            "step": "unzip",
            "zipFile": {"resource": "bundled", "path": "/current-woo.zip"},
            "extractToPath": "/wordpress/wp-content/plugins",
        },
        stage("after"),
    ],
}
Path(sys.argv[1]).write_text(json.dumps(blueprint, indent=2) + "\n", encoding="utf-8")
print(sys.argv[1])
PY
printf '%s\n' "$BUNDLE"
