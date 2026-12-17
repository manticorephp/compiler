#!/usr/bin/env bash
# A raise whose message names a value or a class (LowerExceptions::raiseParts: "Cannot assign " . <value> . " to property
# …", "Call to undefined method " . <class> . "::m()") passes its parts to one shared helper per (class, shape),
# `nrt_raisep_<shape>_<id>`, which builds the message and raises; the site's cold block is the moves and the call, not
# the value-name / class-name lookups, the concatenations and their releases. 40 functions with one such store each.
# Measured (the 40 functions): 134.2 KB at 0bde982fc (which also printed "bool" for true), 99.8 KB, no value-name call.
#   [MC=compiler] bash tests/native/raise_parts_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'class A { public array $a = []; }'
  for i in $(seq 0 39); do echo "function f$i(mixed \$v): string { \$o = new A(); try { \$o->a = \$v; return 'ok$i'; } catch (TypeError \$e) { return \$e->getMessage(); } }"; done
  for i in $(seq 0 39); do echo "echo f$i([$i]), ' ', f$i($i % 2 === 0 ? true : $i), \"\\n\";"; done
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL raise_parts_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL raise_parts_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(objdump -d --no-show-raw-insn "$tmp/c" | awk '/^[0-9a-f]+ </ { fn = $2; next } $2 == "bl" && $NF ~ /cell_valname/ && fn ~ /^<_php_f[0-9]+>/ { n++ } END { print n + 0 }')
if [ "$n" -gt 0 ]; then
  echo "FAIL raise_parts_size: $n value-name calls in the raising functions (limit 0): the message is built at the site again"
  exit 1
fi
echo "raise_parts_size: $n value-name calls in the raising functions (limit 0)"
