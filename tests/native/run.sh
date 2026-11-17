#!/usr/bin/env bash
# Native backend cases: compile each with bin/manticore --backend=native, diff vs expected/ (php's output).
#   bash tests/native/run.sh [--asm] [-k substr]
#   default: our encoder + Mach-O writer;  --asm: text assembly assembled by cc (cross-checks the encoder)
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
asm=; filter=
while [ $# -gt 0 ]; do
  case $1 in --asm) asm=--emit-asm ;; -k) filter=$2; shift ;; esac; shift
done
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
pass=0; fail=0
for src in "$root"/tests/native/cases/*.php; do
  name=$(basename "$src" .php)
  [ -n "$filter" ] && [[ $name != *$filter* ]] && continue
  if ! "$root/bin/manticore" compile --backend=native $asm --quiet "$src" -o "$tmp/$name" 2> "$tmp/$name.err"; then
    echo "FAIL $name (compile): $(tail -3 "$tmp/$name.err")"; fail=$((fail+1)); continue
  fi
  if "$tmp/$name" > "$tmp/$name.out" 2>&1 && diff -q "$tmp/$name.out" "$root/tests/native/expected/$name.out" > /dev/null; then
    pass=$((pass+1))
  else
    echo "FAIL $name"; diff "$tmp/$name.out" "$root/tests/native/expected/$name.out" | head -10; fail=$((fail+1))
  fi
done
echo "native: $pass passed, $fail failed"
[ $fail -eq 0 ]
