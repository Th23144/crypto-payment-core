#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$ROOT/dist"
PLUGIN_NAME="spatial-flow-crypto-pay"
SOURCE="$ROOT/integrations/woocommerce/$PLUGIN_NAME"
TARGET="$DIST/$PLUGIN_NAME"
VENDOR="$TARGET/vendor/crypto-payment-core"
ZIP="$DIST/${PLUGIN_NAME}-core-migration-dev.zip"

rm -rf "$TARGET" "$ZIP"
mkdir -p "$DIST" "$TARGET" "$VENDOR"

cp -R "$SOURCE"/. "$TARGET"/
mkdir -p "$VENDOR/src"
cp "$ROOT/core/autoload.php" "$VENDOR/autoload.php"
cp -R "$ROOT/core/src"/. "$VENDOR/src"/

find "$TARGET" -type f -name '*.php' -print0 | while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
done

(
  cd "$DIST"
  zip -qr "$(basename "$ZIP")" "$PLUGIN_NAME"
)

printf '%s\n' "$ZIP"
