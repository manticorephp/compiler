#!/usr/bin/env bash
#
# Classes of a NATIVE library in a program the library does not know: the application subclasses them, mixes them with its
# own and hands them callbacks. tests/libs/open is the whole fixture (two libraries, one application); each
# tests/libs/open/cases/<name>.txt is a library source, `---`, an application source, `---`, php's output — or
# `refused: <text>`, what the build must say.
#
#   bash tools/libopen_smoke.sh [-k <substr>] [--record]    # --record: write php's output into the cases that expect one
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
MC="${MANTICORE:-$ROOT/bin/manticore}"
FIX="$ROOT/tests/libs/open"
WORK="$FIX/.work"
only=""
record=0
while [ $# -gt 0 ]; do
    case "$1" in
        -k) only="$2"; shift ;;
        --record) record=1 ;;
        *) echo "usage: libopen_smoke.sh [-k <substr>] [--record]"; exit 2 ;;
    esac
    shift
done
if [ ! -x "$MC" ]; then
    echo "libopen: no bin/manticore — run bin/build first"
    exit 1
fi

fails=0
fail() { printf 'FAIL %s\n' "$*"; fails=$((fails + 1)); }
# object handles are numbered per allocation site, php's globally (as in libclass_smoke.sh)
norm() { sed -E "s/\)#[0-9]+/)#?/; s,called in [^ ]*/app/,called in app/," "$1"; }
part() { awk -v p="$2" '/^---$/ { n++; next } n == p' "$1"; }

rm -rf "$WORK"
mkdir -p "$WORK"
if [ -z "$only" ]; then
    if ! "$MC" build --backend=native "$FIX/manticore.json" > "$WORK/build.log" 2>&1; then
        fail "build"
        tail -20 "$WORK/build.log"
    else
        "$WORK/openapp" > "$WORK/got.out" 2>&1 || fail "openapp exited rc=$?"
        diff <(norm "$FIX/expected.out") <(norm "$WORK/got.out") || fail "output differs from php"
    fi
fi
for c in "$FIX"/cases/*"$only"*.txt; do
    n="$(basename "$c" .txt)"
    d="$WORK/$n"
    mkdir -p "$d/lib" "$d/app"
    part "$c" 0 > "$d/lib/L.php"
    part "$c" 1 > "$d/app/main.php"
    part "$c" 2 > "$d/want"
    if [ "$record" = 1 ] && ! grep -q '^refused: ' "$d/want"; then
        echo '<?php require __DIR__ . "/lib/L.php"; require __DIR__ . "/app/main.php";' > "$d/all.php"
        php -d xdebug.mode=off -d display_errors=stderr "$d/all.php" > "$d/want" || { fail "$n: php refuses it"; continue; }
        [ -z "$(tail -c 1 "$d/want")" ] || echo >> "$d/want"
        { part "$c" 0; echo '---'; part "$c" 1; echo '---'; sed -E "s,called in [^ ]*/app/,called in app/," "$d/want"; } > "$d/new"
        cp "$d/new" "$c"
        continue
    fi
    cat > "$d/manticore.json" <<JSON
{ "libraries": [ { "name": "l", "src": "lib", "output": "l.o" } ],
  "applications": [ { "name": "a", "src": "app", "entry": "app/main.php", "output": "a.bin", "libraries": ["l"] } ] }
JSON
    "$MC" build --backend=native "$d/manticore.json" > "$d/log" 2>&1
    rc=$?
    if grep -q '^refused: ' "$d/want"; then
        want="$(sed -n 's/^refused: //p' "$d/want")"
        if [ "$rc" -eq 0 ]; then fail "$n: expected a refusal, the build succeeded"; continue; fi
        grep -qF "$want" "$d/log" || { fail "$n: refused, but not with: $want"; tail -5 "$d/log"; }
        continue
    fi
    if [ "$rc" -ne 0 ]; then fail "$n: build"; tail -5 "$d/log"; continue; fi
    (cd "$d" && ulimit -t 20 && ./a.bin > got 2> err) || { fail "$n: exited rc=$?"; tail -5 "$d/err"; }
    [ -z "$(tail -c 1 "$d/got")" ] || echo >> "$d/got"
    diff <(norm "$d/want") <(norm "$d/got") || fail "$n: output differs from php"
done
rm -rf "$WORK"

if [ "$fails" -eq 0 ]; then
    echo "=== RESULT: libopen OK"
    exit 0
fi
echo "=== RESULT: libopen $fails failure(s)"
exit 1
