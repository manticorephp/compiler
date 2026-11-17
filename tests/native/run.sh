#!/usr/bin/env bash
# Native backend cases: compile each with bin/manticore --backend=native, diff vs expected/ (php's output).
#   [MC=compiler] bash tests/native/run.sh [--asm] [-k substr]
#   default: our encoder + Mach-O writer;  --asm: text assembly assembled by cc (cross-checks the encoder)
# stdout is compared alone against expected/<name>.out. Optional sidecars: expected/<name>.rc (exit code, default 0)
# and expected/<name>.err (the binary's stderr, verbatim — the uncaught-exception line is the LLVM binary's, not php's).
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
asm=; filter=
while [ $# -gt 0 ]; do
  case $1 in --asm) asm=--emit-asm ;; -k) filter=$2; shift ;; esac; shift
done
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
pass=0; fail=0
for src in "$root"/tests/native/cases/*.php; do
  name=$(basename "$src" .php)
  [ -n "$filter" ] && [[ $name != *$filter* ]] && continue
  if ! "$mc" compile --backend=native $asm --quiet "$src" -o "$tmp/$name" 2> "$tmp/$name.cerr"; then
    echo "FAIL $name (compile): $(tail -3 "$tmp/$name.cerr")"; fail=$((fail+1)); continue
  fi
  "$tmp/$name" > "$tmp/$name.out" 2> "$tmp/$name.err"; rc=$?
  want_rc=0; [ -f "$root/tests/native/expected/$name.rc" ] && want_rc=$(tr -d '[:space:]' < "$root/tests/native/expected/$name.rc")
  ok=1
  diff -q "$tmp/$name.out" "$root/tests/native/expected/$name.out" > /dev/null || ok=0
  [ "$rc" = "$want_rc" ] || ok=0
  if [ -f "$root/tests/native/expected/$name.err" ]; then
    diff -q "$tmp/$name.err" "$root/tests/native/expected/$name.err" > /dev/null || ok=0
  fi
  if [ $ok = 1 ]; then
    pass=$((pass+1))
  else
    echo "FAIL $name (rc $rc, want $want_rc)"; diff "$tmp/$name.out" "$root/tests/native/expected/$name.out" | head -10
    [ -f "$root/tests/native/expected/$name.err" ] && diff "$tmp/$name.err" "$root/tests/native/expected/$name.err" | head -5
    fail=$((fail+1))
  fi
done
echo "native: $pass passed, $fail failed"
[ $fail -eq 0 ]
