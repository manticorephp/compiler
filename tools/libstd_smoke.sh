#!/usr/bin/env bash
#
# The stdlib as a native library (docs/design/native/libraries.md, "The stdlib"): build its object with the native
# backend, then run AOT cases against it.
#
#   bash tools/libstd_smoke.sh            # the chosen subsets
#   bash tools/libstd_smoke.sh <substr>…  # `tests/aot/run.sh -k` filters
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
export MANTICORE="${MANTICORE:-$ROOT/bin/manticore}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
[ $# -gt 0 ] || set -- json sprintf str_ preg date mb_ stream file sort

"$MANTICORE" compile --backend=native --emit-library --runtime --no-analyze src/Runtime -o "$WORK/std.o" > "$WORK/log" 2>&1 \
    || { tail -5 "$WORK/log"; echo "=== RESULT: libstd FAILED (build)"; exit 1; }
rc=0
# a program that ignores the switch would pass every case
echo '<?php echo str_pad(json_encode([$argc, "a" => 1.5]), 20, "-"), "\n";' > "$WORK/a.php"
NBE_STDLIB="$WORK/std.o" "$MANTICORE" compile "$WORK/a.php" -o "$WORK/a" > "$WORK/log" 2>&1 && nm "$WORK/a" | grep -q '__mclib_' \
    || { tail -5 "$WORK/log"; echo "FAIL: the program does not call the object"; rc=1; }
for k in "$@"; do
    NBE_STDLIB="$WORK/std.o" bash tests/aot/run.sh -j "${JOBS:-4}" -k "$k" > "$WORK/log" 2>&1 || { grep -v '^PASS' "$WORK/log" | head -20; rc=1; }
    tail -1 "$WORK/log"
done
[ $rc = 0 ] && echo "=== RESULT: libstd OK" || echo "=== RESULT: libstd FAILED"
exit $rc
