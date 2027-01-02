#!/usr/bin/env bash
#
# AOT cases with their declarations moved to a NATIVE library (docs/design/native/libraries.md): each case of
# tests/aot/cases is split by tools/libsplit.php into a library (functions, classes, constants) and an application (what
# runs), built with --backend=native, and its output compared with the case's own expected one.
#
#   bash tools/libsplit.sh                     # the chosen set, tests/libs/split.txt: every one must pass
#   bash tools/libsplit.sh -k <substr>         # cases of tests/aot/cases by name (-n <N>: every Nth of them)
#   -j <N>: N cases at a time (default 4); -r <dir>: keep the verdicts and the logs there
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
export MC="${MANTICORE:-$ROOT/bin/manticore}" ROOT
only=""; jobs=4; every=1; keep=""
while [ $# -gt 0 ]; do
    case "$1" in
        -k) only="$2"; shift ;;
        -j) jobs="$2"; shift ;;
        -n) every="$2"; shift ;;
        -r) keep="$2"; shift ;;
        *) sed -n '3,12p' "$0"; exit 2 ;;
    esac
    shift
done
[ -x "$MC" ] || { echo "libsplit: no bin/manticore — run bin/build first"; exit 1; }
WORK="${keep:-$(mktemp -d)}"
mkdir -p "$WORK"
export WORK
[ -n "$keep" ] || trap 'rm -rf "$WORK"' EXIT

one() {
    source "$ROOT/tools/lib/limit.sh"
    local n="$1" d="$WORK/$1" src="$ROOT/tests/aot/cases/$1.php" want="$ROOT/tests/aot/expected/$1.out" rc=0
    [ -f "$ROOT/tests/aot/expected/$n.darwin.out" ] && [ "$(uname -s)" = Darwin ] && want="$ROOT/tests/aot/expected/$n.darwin.out"
    [ -f "$ROOT/tests/aot/expected/$n.linux.out" ] && [ "$(uname -s)" = Linux ] && want="$ROOT/tests/aot/expected/$n.linux.out"
    [ -f "$want" ] || { echo "NONE $n"; return; }
    rm -rf "$d"; mkdir -p "$d"
    php -d xdebug.mode=off "$ROOT/tools/libsplit.php" "$src" "$d" 2> "$d/log" || { [ $? = 3 ] && echo "NONE $n" || echo "SPLIT $n: $(head -1 "$d/log")"; rm -rf "$d"; return; }
    mc_limit 300 "$MC" build --backend=native -j 1 "$d/manticore.json" > "$d/log" 2>&1 || rc=$?
    if [ $rc -ne 0 ]; then
        echo "BUILD $n: $(grep -v '^\s*$\|^build: \(library\|application\) [^ ]*$\|^#' "$d/log" | tail -1 | cut -c1-300)"
        rm -f "$d"/*.o "$d"/a.bin; return
    fi
    (cd "$ROOT" && mc_limit 60 "$d/a.bin" > "$d/got" 2> "$d/err") || rc=$?
    rm -f "$d"/*.o "$d"/a.bin
    # (the source file of a declaration is another now)
    local norm='s,[^ "(]*/(lib/L|app/[A-Za-z0-9_]*)\.php,FILE,g; s,[^ "(]*tests/aot/cases/[A-Za-z0-9_]*\.php,FILE,g; s,\)#[0-9]+,)#?,'
    if [ -f "$ROOT/tests/aot/cases/$n.sed" ]; then sed -f "$ROOT/tests/aot/cases/$n.sed" "$d/got" > "$d/g1"; sed -f "$ROOT/tests/aot/cases/$n.sed" "$want" > "$d/w1"; else cp "$d/got" "$d/g1"; cp "$want" "$d/w1"; fi
    sed -E "$norm" "$d/g1" > "$d/g"; sed -E "$norm" "$d/w1" > "$d/w"
    [ -z "$(tail -c 1 "$d/g")" ] || echo >> "$d/g"
    [ -z "$(tail -c 1 "$d/w")" ] || echo >> "$d/w"
    if [ $rc -ne 0 ]; then echo "EXIT $n: rc=$rc $(head -1 "$d/err" | cut -c1-200)"; return; fi
    if cmp -s "$d/w" "$d/g"; then echo "PASS $n"; [ -n "${KEEP_ALL:-}" ] || rm -rf "$d"; else echo "DIFF $n: $(diff "$d/w" "$d/g" | sed -n '2,3p' | tr '\n' ' ' | cut -c1-200)"; fi
}
export -f one

if [ -n "$only" ] || [ "$every" -gt 1 ]; then
    list="$(for f in tests/aot/cases/*"$only"*.php; do basename "$f" .php; done | awk -v n="$every" 'NR % n == 0')"
else
    list="$(grep -v '^#\|^$' tests/libs/split.txt)"
fi
printf '%s\n' "$list" | xargs -P "$jobs" -I{} bash -c 'one "$1"' _ {} > "$WORK/verdicts" 2>/dev/null
sort -o "$WORK/verdicts" "$WORK/verdicts"
grep -v '^PASS\|^NONE' "$WORK/verdicts"
echo "=== RESULT: libsplit $(cut -d' ' -f1 "$WORK/verdicts" | uniq -c | tr -s ' \n' ' ')"
! grep -qv '^PASS\|^NONE' "$WORK/verdicts"
