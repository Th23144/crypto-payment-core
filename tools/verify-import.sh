#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PLUGIN="$ROOT/integrations/woocommerce/spatial-flow-crypto-pay"

if [[ ! -d "$PLUGIN" ]]; then
  echo "Missing imported WooCommerce plugin: $PLUGIN" >&2
  exit 1
fi

count=0
while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
  count=$((count + 1))
done < <(find "$PLUGIN" -type f -name '*.php' -print0)

echo "PHP syntax OK: $count files"

echo "Plugin version:"
grep -E '^ \* Version:|^define\(.SF_CRYPTO_PAY_VERSION' "$PLUGIN/spatial-flow-crypto-pay.php" || true
