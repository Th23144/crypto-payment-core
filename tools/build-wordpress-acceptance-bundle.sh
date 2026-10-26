#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUNDLE="$ROOT/dist/m5-wordpress-playground"
PLUGIN_ZIP="$ROOT/dist/spatial-flow-crypto-pay-core-migration-dev.zip"

"$ROOT/tools/build-woocommerce-plugin.sh" >/dev/null
rm -rf "$BUNDLE"
mkdir -p "$BUNDLE"
cp "$PLUGIN_ZIP" "$BUNDLE/spatial-flow-crypto-pay.zip"
HARNESS_DIR="$BUNDLE/crypto-payment-core-m5-acceptance"
mkdir -p "$HARNESS_DIR"
cp "$ROOT/tests/wordpress/m5-acceptance.php" "$HARNESS_DIR/crypto-payment-core-m5-acceptance.php"
(
  cd "$BUNDLE"
  zip -qr "m5-acceptance.zip" "crypto-payment-core-m5-acceptance"
)
rm -rf "$HARNESS_DIR"

cat > "$BUNDLE/blueprint.json" <<'JSON'
{
  "$schema": "https://playground.wordpress.net/blueprint-schema.json",
  "preferredVersions": {
    "php": "8.3",
    "wp": "6.9.4"
  },
  "features": {
    "networking": true
  },
  "steps": [
    {
      "step": "installPlugin",
      "pluginData": {
        "resource": "url",
        "url": "https://downloads.wordpress.org/plugin/woocommerce.10.4.3.zip"
      },
      "options": {
        "activate": true
      }
    },
    {
      "step": "installPlugin",
      "pluginData": {
        "resource": "bundled",
        "path": "/spatial-flow-crypto-pay.zip"
      },
      "options": {
        "activate": true
      }
    },
    {
      "step": "installPlugin",
      "pluginData": {
        "resource": "bundled",
        "path": "/m5-acceptance.zip"
      },
      "options": {
        "activate": true
      }
    },
    {
      "step": "runPHP",
      "code": "<?php require '/wordpress/wp-load.php'; $result = CPC_M5_Woo_Acceptance::run(); $json = wp_json_encode($result); if (file_put_contents('/acceptance-results/m5.json', $json) === false) { throw new Exception('Could not persist M5 acceptance evidence'); } echo 'M5_WOO_ACCEPTANCE=' . $json . PHP_EOL; if (empty($result['ok'])) { throw new Exception('M5 Woo acceptance failed: ' . $json); }"
    }
  ]
}
JSON

python3 - <<'PY' "$BUNDLE/blueprint.json"
import json, sys
with open(sys.argv[1], 'r', encoding='utf-8') as f:
    json.load(f)
print(sys.argv[1])
PY

printf '%s\n' "$BUNDLE"
