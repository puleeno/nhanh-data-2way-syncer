#!/usr/bin/env bash
# Apply local patches to the vendored Nhanh SDK.
# Safe to run repeatedly: already-applied hunks are skipped.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SDK="$ROOT/vendor/puleeno/nhanh-vn-sdk"

if [ ! -d "$SDK" ]; then
    echo "[nhanh-syncer] SDK not installed; skipping patches."
    exit 0
fi

for patch in "$ROOT"/patches/*.patch; do
    [ -f "$patch" ] || continue
    echo "[nhanh-syncer] Applying $(basename "$patch")"
    (cd "$SDK" && patch -p1 --forward --batch -r /dev/null < "$patch") || true
done
