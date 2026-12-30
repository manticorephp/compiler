#!/usr/bin/env bash
#
# Native libraries gate (docs/design/native/libraries.md): a functions-only library built by the native backend holds
# its own code only, links into a native application, and behaves as php runs the same sources. What the native backend
# cannot hold in a library yet falls back to LLVM with the reason, or is an error under --backend=native.
set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT" || exit 1
MC="$ROOT/bin/manticore"
FIX="$ROOT/tests/libs/functions"
WORK="$FIX/.work"
[ -x "$MC" ] || { echo "libfn: no bin/manticore — run bin/build first"; exit 1; }

fails=0
fail() { printf 'FAIL %s\n' "$*"; fails=$((fails + 1)); }

rm -rf "$WORK"
mkdir -p "$WORK"

# ── the library and its application, no backend named ─────────────────────────
if ! "$MC" build "$FIX/manticore.json" > "$WORK/build.log" 2>&1; then
    fail "build"; tail -20 "$WORK/build.log"; exit 1
fi
grep -q "backend=llvm" "$WORK/build.log" && fail "a functions-only library fell back to LLVM: $(grep backend=llvm "$WORK/build.log")"
defined="$(nm "$WORK/text.o" | grep -v ' [Uu] ')"
printf '%s\n' "$defined" | grep -q '__nrt_' && fail "the library object defines runtime helpers"
foreign="$(printf '%s\n' "$defined" | grep -E ' [Tt] ' | grep -v 'Text\|[ _]nrt_ct_lib_[0-9a-f]*$')"
[ -n "$foreign" ] && fail "the library object defines functions that are not its own: $(printf '%s\n' "$foreign" | head -10)"
nm "$WORK/text.o" | grep -q ' U .*__nrt_' || fail "the library object references no runtime helper"
"$WORK/app" > "$WORK/got.out" 2>&1; rc=$?
[ "$rc" = 3 ] || fail "the application exited rc=$rc, not its exit(3)"
diff -u "$FIX/expected.txt" "$WORK/got.out" > "$WORK/out.diff" || { fail "output differs from php"; head -20 "$WORK/out.diff"; }

# ── built apart: the application in a process of its own ──────────────────────
rm -f "$WORK/app"
"$MC" build --apps-only --backend=native "$FIX/manticore.json" > "$WORK/apps.log" 2>&1 || { fail "--apps-only"; tail -5 "$WORK/apps.log"; }
"$WORK/app" 2>&1 | cmp -s - "$FIX/expected.txt" || fail "output differs when the application is built apart"

# ── a library of another runtime is refused ───────────────────────────────────
cp "$WORK/text.o.sig" "$WORK/keep.sig"
sed -E 's/("native":\["[^"]*",")[0-9a-f]{4}/\10000/' "$WORK/keep.sig" > "$WORK/text.o.sig"
rm -f "$WORK/app"
"$MC" build --apps-only --backend=native "$FIX/manticore.json" > "$WORK/abi.log" 2>&1 && fail "a library of another runtime was linked"
grep -q "another runtime" "$WORK/abi.log" || { fail "no reason for refusing the runtime"; tail -5 "$WORK/abi.log"; }

# ── every target ──────────────────────────────────────────────────────────────
for t in darwin/arm64 darwin/x86_64 linux/arm64 linux/x86_64; do
    "$MC" compile --backend=native --emit-library --no-analyze --os "${t%/*}" --arch "${t#*/}" "$FIX/lib" -o "$WORK/x.o" > "$WORK/x.log" 2>&1 \
        || { fail "library for $t"; tail -5 "$WORK/x.log"; }
    grep -q "\"native\":\[\"${t%/*}-${t#*/}\"" "$WORK/x.o.sig" || fail "the .sig does not name $t"
    rm -f "$WORK/x.o" "$WORK/x.o.sig"
done

# ── what a native library cannot hold yet ─────────────────────────────────────
mkdir -p "$WORK/cls/lib" "$WORK/cls/app"
echo '<?php namespace C; trait T { public function t(): int { return 1; } } class P { use T; public function __construct(public int $x) {} } function mk(int $x): P { return new P($x); }' > "$WORK/cls/lib/p.php"
echo '<?php echo \C\mk(5)->x, "\n";' > "$WORK/cls/app/main.php"
echo '{"libraries":[{"name":"c","src":"lib","output":"c.o"}],"applications":[{"name":"a","src":"app","entry":"app/main.php","output":"a","libraries":["c"]}]}' > "$WORK/cls/manticore.json"
"$MC" build "$WORK/cls/manticore.json" > "$WORK/cls.log" 2>&1 || { fail "class library fallback"; tail -5 "$WORK/cls.log"; }
grep -q "a native library cannot hold a trait; building the libraries with --backend=llvm" "$WORK/cls.log" || fail "the fallback names no reason"
[ "$("$WORK/cls/a" 2>&1)" = 5 ] || fail "the fallback application's output"
before="$(cksum "$WORK/cls/c.o" "$WORK/cls/c.o.sig")"
"$MC" build --backend=native "$WORK/cls/manticore.json" > "$WORK/cls2.log" 2>&1 && fail "--backend=native built a library with a trait"
[ "$before" = "$(cksum "$WORK/cls/c.o" "$WORK/cls/c.o.sig")" ] || fail "a refused build changed the old .o / .sig pair"

if [ "$fails" -eq 0 ]; then echo "=== RESULT: libfn OK"; exit 0; fi
echo "=== RESULT: libfn $fails failure(s)"
exit 1
