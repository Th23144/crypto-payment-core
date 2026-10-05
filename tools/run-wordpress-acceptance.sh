#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUNDLE="$($ROOT/tools/build-wordpress-acceptance-bundle.sh | tail -n 1)"
WORKDIR="$(mktemp -d)"
trap 'rm -rf "$WORKDIR"' EXIT

cd "$WORKDIR"
# Pinned because this command shape is part of the M5 release gate. Updating
# Playground should be an explicit dependency change, not CI drift.
npx --yes @wp-playground/cli@3.1.19 run-blueprint --blueprint="$BUNDLE" --blueprint-may-read-adjacent-files
