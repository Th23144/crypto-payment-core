#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
BUNDLE="$(bash "$ROOT/tools/build-v030-real-upgrade-bundle.sh" | tail -n 1)"
WORKDIR="$(mktemp -d)"
trap 'rm -rf "$WORKDIR"' EXIT

cd "$WORKDIR"
npx --yes @wp-playground/cli@3.1.19 run-blueprint \
  --wp=6.9.4 --php=8.3 \
  --blueprint="$BUNDLE" \
  --blueprint-may-read-adjacent-files
