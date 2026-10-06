#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

A="$TMP/a"
B="$TMP/b"
mkdir -p "$A" "$B"

ZIP_A="$(CPC_DIST_DIR="$A" "$ROOT/tools/build-woocommerce-plugin.sh")"
ZIP_B="$(CPC_DIST_DIR="$B" "$ROOT/tools/build-woocommerce-plugin.sh")"

SHA_A="$(sha256sum "$ZIP_A" | awk '{print $1}')"
SHA_B="$(sha256sum "$ZIP_B" | awk '{print $1}')"
if [[ "$SHA_A" != "$SHA_B" ]]; then
  printf '%s\n' "FAIL  repeated Woo artifact builds produced different SHA256 values." >&2
  printf '%s\n' "A=$SHA_A" "B=$SHA_B" >&2
  exit 1
fi

cmp "$A/spatial-flow-crypto-pay-core-migration-dev.provenance.json"     "$B/spatial-flow-crypto-pay-core-migration-dev.provenance.json"

python3 - "$ZIP_A" "$ROOT" <<'PY'
import hashlib
import json
import subprocess
import sys
import zipfile
from pathlib import Path

archive = Path(sys.argv[1])
root = Path(sys.argv[2])
expected_commit = subprocess.check_output(["git","-C",str(root),"rev-parse","HEAD"], text=True).strip()
expected_tree = subprocess.check_output(["git","-C",str(root),"rev-parse","HEAD^{tree}"], text=True).strip()
expected_epoch = int(subprocess.check_output(["git","-C",str(root),"show","-s","--format=%ct","HEAD"], text=True).strip())

with zipfile.ZipFile(archive) as zf:
    names = zf.namelist()
    if names != sorted(names):
        raise SystemExit("archive entries are not lexically sorted")
    if len(names) != len(set(names)):
        raise SystemExit("archive contains duplicate paths")
    if not names or not all(name.startswith("spatial-flow-crypto-pay/") for name in names):
        raise SystemExit("archive top-level plugin directory is invalid")
    provenance_name = "spatial-flow-crypto-pay/BUILD-PROVENANCE.json"
    if provenance_name not in names:
        raise SystemExit("embedded BUILD-PROVENANCE.json is missing")
    provenance = json.loads(zf.read(provenance_name))
    if provenance["source_commit"] != expected_commit:
        raise SystemExit("embedded source_commit does not match HEAD")
    if provenance["source_tree"] != expected_tree:
        raise SystemExit("embedded source_tree does not match HEAD tree")
    if provenance["source_date_epoch"] != expected_epoch:
        raise SystemExit("embedded source_date_epoch does not match commit timestamp")
    if provenance["plugin_version"] != "0.3.0":
        raise SystemExit("unexpected plugin version in provenance")
    timestamps = {entry.date_time for entry in zf.infolist()}
    if len(timestamps) != 1:
        raise SystemExit("archive entries do not share one normalized timestamp")

digest = hashlib.sha256(archive.read_bytes()).hexdigest()
sidecar = archive.with_suffix(".sha256").read_text(encoding="utf-8").strip().split()[0]
if digest != sidecar:
    raise SystemExit("SHA256 sidecar does not match artifact")
print(f"PASS  reproducible Woo artifact SHA256 {digest}")
PY

RELEASE="$ROOT/dist/release"
rm -rf "$RELEASE"
mkdir -p "$RELEASE"
cp "$A/spatial-flow-crypto-pay-core-migration-dev.zip" "$RELEASE/"
cp "$A/spatial-flow-crypto-pay-core-migration-dev.sha256" "$RELEASE/"
cp "$A/spatial-flow-crypto-pay-core-migration-dev.provenance.json" "$RELEASE/"

printf '%s\n' "$RELEASE"
