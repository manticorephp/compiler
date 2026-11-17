#!/usr/bin/env bash
# Native backend probe: compile each case with tools/native_probe.php, diff vs expected/.
#   bash tests/native/run.sh [--obj | --native] [-k substr]
#   --native: bin/manticore compile --backend=native instead of the Zend probe
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
sig=${MC_SIG:-$root/lib/manticore_stdlib.o.sig}
[ -f "$sig" ] || sig=$root/../manticore/lib/manticore_stdlib.o.sig
mode=; filter=; native=
while [ $# -gt 0 ]; do
  case $1 in --obj) mode=--obj ;; --native) native=1 ;; -k) filter=$2; shift ;; esac; shift
done
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
pass=0; fail=0
for src in "$root"/tests/native/cases/*.php; do
  name=$(basename "$src" .php)
  [ -n "$filter" ] && [[ $name != *$filter* ]] && continue
  if [ -n "$native" ]; then
    "$root/bin/manticore" compile --backend=native --quiet "$src" -o "$tmp/$name" 2> "$tmp/$name.err"
  else
    MC_SRC=$root/src MC_SIG=$sig MANTICORE_PRELUDE=$root/prelude \
      php -d memory_limit=2048M -d xdebug.mode=off -d error_reporting=0 \
      "$root/tools/native_probe.php" "$src" -o "$tmp/$name" $mode 2> "$tmp/$name.err"
  fi
  if [ $? -ne 0 ]; then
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
