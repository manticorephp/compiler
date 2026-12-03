#!/usr/bin/env bash
# Shared cell-switch guard (stdlib.md §83, class-tables.md phase 3): M functions with the same operation through a cell
# receiver (ArrayAccess read / isset / `??` / store / unset, count(), property read / isset / unset) must cost about ONE
# helper per operation, and a function's size must not grow with the number of classes of the program.
# The compile runs the forked lowering workers (NBE_PAR_MIN=0 -j 2) with NBE_WORKER_TRACE=1.
#   [MC=compiler] bash tests/native/cell_share_size.sh
# Measured (12 functions of each kind, 24 classes): old inline switches 13 308 blocks in the functions; shared helpers 5 628
# (+ 14 helpers of 874 blocks). Limits: functions <= 7 000, helpers <= 20, and the function total with 96 classes within 1.2x of 24.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
fn_limit=${CELL_SHARE_FN_LIMIT:-7000}
helper_limit=${CELL_SHARE_HELPERS:-20}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() { # gen M CLASSES
  local M=$1 NC=$2
  echo '<?php'
  for i in $(seq 0 $((NC-1))); do
    k=$((i % 6))
    echo "class A$i implements ArrayAccess, Countable { public \$p$k = $i; private \$sec = 1; protected \$pro = 2; public function offsetGet(mixed \$k): mixed { return \$k . '$k'; } public function offsetExists(mixed \$k): bool { return \$k !== 'no$k'; } public function offsetSet(mixed \$k, mixed \$v): void { global \$log; \$log[] = '$k'; } public function offsetUnset(mixed \$k): void { global \$log; \$log[] = 'u$k'; } public function count(): int { return $k; } }"
  done
  echo '$log = [];'
  for i in $(seq 0 $((M-1))); do
    cat <<PHP
function g$i(mixed \$o, mixed \$p, string \$k): string { return \$o[\$k] . \$p['b$i'] . \$o[$i]; }
function e$i(mixed \$o, string \$k): string { return (isset(\$o[\$k]) ? 'y' : 'n') . (isset(\$o['no$i']) ? 'y' : 'n'); }
function c$i(mixed \$o, string \$k): string { return (\$o[\$k] ?? 'z') . (\$o['no$i'] ?? 'z'); }
function s$i(mixed \$o, string \$k): void { \$o[\$k] = $i; \$o[] = 5; }
function u$i(mixed \$o, string \$k): void { unset(\$o[\$k]); }
function p$i(mixed \$o): string { return (\$o->p0 ?? 'x') . (isset(\$o->p1) ? 'y' : 'n'); }
function r$i(mixed \$o): string { try { return \$o->sec . \$o->p2; } catch (Error \$e) { return \$e->getMessage(); } }
function n$i(mixed \$o): int { return count(\$o); }
PHP
  done
  echo -n '$a = ['; for i in $(seq 0 $((NC-1))); do echo -n "new A$i, "; done; echo '];'
  echo 'foreach ($a as $o) {'
  for i in $(seq 0 $((M-1))); do
    echo "  echo g$i(\$o, \$a[1], 'k'), e$i(\$o, 'k'), c$i(\$o, 'k'), p$i(\$o), r$i(\$o), n$i(\$o), \"\\n\"; s$i(\$o, 'q'); u$i(\$o, 'q');"
  done
  echo '}'
  echo 'echo implode(",", $log), "\n";'
}
run() { # run NC -> prints "<function blocks> <helpers> <helper blocks>"
  local NC=$1 M=12
  gen $M $NC > "$tmp/c$NC.php"
  php -d xdebug.mode=off "$tmp/c$NC.php" > "$tmp/c$NC.want" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/c$NC.php" -o "$tmp/c$NC" 2> "$tmp/c$NC.trace" || { echo "FAIL cell_share_size: compile ($NC classes)"; tail -5 "$tmp/c$NC.trace"; exit 1; }
  "$tmp/c$NC" > "$tmp/c$NC.got" 2>&1
  cmp -s "$tmp/c$NC.got" "$tmp/c$NC.want" || { echo "FAIL cell_share_size: output differs from php ($NC classes)"; diff "$tmp/c$NC.got" "$tmp/c$NC.want" | head -5; exit 1; }
  local f=0 h hb
  for k in g e c s u p r n; do
    for i in $(seq 0 $((M-1))); do
      n=$(sed -n "s/^worker lowered $k$i: \([0-9]*\) blocks.*/\1/p" "$tmp/c$NC.trace" | head -1)
      [ -n "$n" ] || { echo "FAIL cell_share_size: no 'worker lowered $k$i' line (the worker path did not run)"; exit 1; }
      f=$((f + n))
    done
  done
  h=$(/usr/bin/grep -c '^worker lowered [A-Za-z_]*__cell[a-z]*_' "$tmp/c$NC.trace")
  hb=$(sed -n 's/^worker lowered [A-Za-z_]*__cell[a-z]*_[^:]*: \([0-9]*\) blocks.*/\1/p' "$tmp/c$NC.trace" | awk '{t+=$1} END{print t+0}')
  echo "$f $h $hb"
}
read -r f24 h24 hb24 <<< "$(run 24)"
read -r f96 h96 hb96 <<< "$(run 96)"
[ -n "${f24:-}" ] && [ -n "${f96:-}" ] || exit 1
echo "cell_share_size: 24 classes: functions $f24 blocks (limit $fn_limit), $h24 helpers of $hb24 blocks (limit $helper_limit); 96 classes: functions $f96, $h96 helpers of $hb96"
if [ "$f24" -gt "$fn_limit" ]; then echo "FAIL cell_share_size: the functions lower to $f24 blocks (limit $fn_limit): cell switches are inline at the sites"; exit 1; fi
if [ "$h24" -gt "$helper_limit" ]; then echo "FAIL cell_share_size: $h24 helpers (limit $helper_limit): helpers are not shared across functions"; exit 1; fi
# a site does not depend on the class set: 4x the classes, the same function sizes (x1.2 at most)
if [ $((f96 * 10)) -gt $((f24 * 12)) ]; then echo "FAIL cell_share_size: the functions grow $f24 -> $f96 blocks with 4x the classes: sites depend on the class set"; exit 1; fi
