#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="${CPC_DIST_DIR:-$ROOT/dist}"
PLUGIN_NAME="spatial-flow-crypto-pay"
SOURCE_REL="integrations/woocommerce/$PLUGIN_NAME"
SOURCE="$ROOT/$SOURCE_REL"
TARGET="$DIST/$PLUGIN_NAME"
VENDOR="$TARGET/vendor/crypto-payment-core"
ARTIFACT_BASENAME="$PLUGIN_NAME-core-migration-dev"
ZIP="$DIST/$ARTIFACT_BASENAME.zip"
PROVENANCE="$DIST/$ARTIFACT_BASENAME.provenance.json"
CHECKSUM="$DIST/$ARTIFACT_BASENAME.sha256"

if [[ "${CPC_ALLOW_DIRTY_BUILD:-0}" != "1" ]]; then
  dirty="$(git -C "$ROOT" status --porcelain --untracked-files=all -- "$SOURCE_REL" core)"
  if [[ -n "$dirty" ]]; then
    printf '%s\n' "Refusing release artifact build from dirty Woo/Core source paths:" >&2
    printf '%s\n' "$dirty" >&2
    exit 1
  fi
fi

SOURCE_COMMIT="${CPC_SOURCE_COMMIT:-$(git -C "$ROOT" rev-parse HEAD)}"
SOURCE_TREE="${CPC_SOURCE_TREE:-$(git -C "$ROOT" rev-parse "$SOURCE_COMMIT^{tree}")}"
if [[ -n "${SOURCE_DATE_EPOCH:-}" ]]; then
  EPOCH="$SOURCE_DATE_EPOCH"
else
  EPOCH="$(git -C "$ROOT" show -s --format=%ct "$SOURCE_COMMIT")"
fi
if [[ ! "$EPOCH" =~ ^[0-9]+$ ]]; then
  printf '%s\n' "SOURCE_DATE_EPOCH must be a non-negative integer." >&2
  exit 1
fi

PLUGIN_VERSION="$(php -r '
  $s=file_get_contents($argv[1]);
  if(!preg_match("/^\\s*\\* Version:\\s*([^\\r\\n]+)$/mi",$s,$m)){fwrite(STDERR,"Plugin Version header missing.\\n");exit(1);}
  echo trim($m[1]);
' "$SOURCE/spatial-flow-crypto-pay.php")"

rm -rf "$TARGET" "$ZIP" "$PROVENANCE" "$CHECKSUM"
mkdir -p "$DIST" "$TARGET" "$VENDOR"

cp -R "$SOURCE"/. "$TARGET"/
mkdir -p "$VENDOR/src"
cp "$ROOT/core/autoload.php" "$VENDOR/autoload.php"
cp -R "$ROOT/core/src"/. "$VENDOR/src"/

find "$TARGET" -type f -name '*.php' -print0 | while IFS= read -r -d '' file; do
  php -l "$file" >/dev/null
done

python3 - "$TARGET/BUILD-PROVENANCE.json" "$SOURCE_COMMIT" "$SOURCE_TREE" "$EPOCH" "$PLUGIN_VERSION" <<'PY'
import json
import sys
from pathlib import Path

path, commit, tree, epoch, version = sys.argv[1:]
payload = {
    "artifact_format": 1,
    "component": "woocommerce-plugin",
    "plugin_slug": "spatial-flow-crypto-pay",
    "plugin_version": version,
    "source_commit": commit,
    "source_tree": tree,
    "source_date_epoch": int(epoch),
}
Path(path).write_text(json.dumps(payload, indent=2, sort_keys=True) + "\n", encoding="utf-8")
PY

cp "$TARGET/BUILD-PROVENANCE.json" "$PROVENANCE"
python3 "$ROOT/tools/reproducible-zip.py" --root "$TARGET" --output "$ZIP" --epoch "$EPOCH"

(
  cd "$DIST"
  sha256sum "$(basename "$ZIP")" > "$(basename "$CHECKSUM")"
)

printf '%s\n' "$ZIP"
