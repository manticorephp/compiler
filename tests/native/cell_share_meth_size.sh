#!/usr/bin/env bash
# Shared cell method-call guard (stdlib.md §84, class-tables.md phase A): M functions that call the same methods through a cell
# receiver (arguments that only read, and arguments that compute) cost about ONE helper per (method, argument types, result type),
# and a function's size does not grow with the number of classes of the program.
# The compile runs the forked lowering workers (NBE_PAR_MIN=0 -j 2) with NBE_WORKER_TRACE=1.
#   [MC=compiler] bash tests/native/cell_share_meth_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
fn_limit=${CELL_METH_FN_LIMIT:-1500}
helper_limit=${CELL_METH_HELPERS:-20}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() { # gen M CLASSES
  local M=$1 NC=$2
  echo '<?php'
  echo '$log = []; function lg(string $s): string { global $log; $log[] = $s; return $s; }'
  for i in $(seq 0 $((NC-1))); do
    k=$((i % 6))
    extra=
    [ $((i % 5)) = 0 ] && extra="public function __call(\$n, \$a) { return 'call$i:' . \$n; }"
    [ $((i % 4)) = 1 ] && [ $((i % 5)) != 0 ] && extra="$extra private function hid(): string { return 'h$i'; }"
    echo "class A$i { public function get(string \$k): string { return '$i' . \$k; } public function add(int \$a, int \$b): int { return \$a + \$b + $k; } public function half(float \$x): float { return \$x / 2 + $k; } public function side(): void { lg('s$i'); } $extra }"
  done
  for i in $(seq 0 $((M-1))); do
    cat <<PHP
function g$i(mixed \$o, string \$k): string { return \$o->get(\$k) . \$o->get('c$i'); }
function a$i(mixed \$o, int \$n): string { return (string)\$o->add(\$n, $i) . \$o->half(\$n + 1.0); }
function l$i(mixed \$o): string { return \$o->get(lg('x$i')); }
function v$i(mixed \$o): void { \$o->side(); }
function h$i(mixed \$o): string { try { return \$o->hid(); } catch (Error \$e) { return 'E'; } }
PHP
  done
  echo -n '$a = ['; for i in $(seq 0 $((NC-1))); do echo -n "new A$i, "; done; echo '];'
  echo 'foreach ($a as $o) {'
  for i in $(seq 0 $((M-1))); do
    echo "  echo g$i(\$o, 'k'), a$i(\$o, 3), l$i(\$o), h$i(\$o), \"\\n\"; v$i(\$o);"
  done
  echo '}'
  echo 'echo implode(",", $log), "\n";'
}
run() { # run NC -> prints "<function blocks> <helpers> <helper blocks>"
  local NC=$1 M=12
  gen $M $NC > "$tmp/c$NC.php"
  php -d xdebug.mode=off "$tmp/c$NC.php" > "$tmp/c$NC.want" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/c$NC.php" -o "$tmp/c$NC" 2> "$tmp/c$NC.trace" || { echo "FAIL cell_share_meth_size: compile ($NC classes)"; tail -5 "$tmp/c$NC.trace"; exit 1; }
  "$tmp/c$NC" > "$tmp/c$NC.got" 2>&1
  cmp -s "$tmp/c$NC.got" "$tmp/c$NC.want" || { echo "FAIL cell_share_meth_size: output differs from php ($NC classes)"; diff "$tmp/c$NC.got" "$tmp/c$NC.want" | head -5; exit 1; }
  local f=0 h hb
  for k in g a l v h; do
    for i in $(seq 0 $((M-1))); do
      n=$(sed -n "s/^worker lowered $k$i: \([0-9]*\) blocks.*/\1/p" "$tmp/c$NC.trace" | head -1)
      [ -n "$n" ] || { echo "FAIL cell_share_meth_size: no 'worker lowered $k$i' line (the worker path did not run)"; exit 1; }
      f=$((f + n))
    done
  done
  h=$(/usr/bin/grep -c '^worker lowered [A-Za-z_]*__cellmm_' "$tmp/c$NC.trace")
  hb=$(sed -n 's/^worker lowered [A-Za-z_]*__cellmm_[^:]*: \([0-9]*\) blocks.*/\1/p' "$tmp/c$NC.trace" | awk '{t+=$1} END{print t+0}')
  echo "$f $h $hb"
}
read -r f24 h24 hb24 <<< "$(run 24)"
read -r f96 h96 hb96 <<< "$(run 96)"
[ -n "${f24:-}" ] && [ -n "${f96:-}" ] || exit 1
echo "cell_share_meth_size: 24 classes: functions $f24 blocks (limit $fn_limit), $h24 helpers of $hb24 blocks (limit $helper_limit); 96 classes: functions $f96, $h96 helpers of $hb96"
if [ "$f24" -gt "$fn_limit" ]; then echo "FAIL cell_share_meth_size: the functions lower to $f24 blocks (limit $fn_limit): method switches are inline at the sites"; exit 1; fi
if [ "$h24" -gt "$helper_limit" ]; then echo "FAIL cell_share_meth_size: $h24 helpers (limit $helper_limit): helpers are not shared across functions"; exit 1; fi
if [ $((f96 * 10)) -gt $((f24 * 12)) ]; then echo "FAIL cell_share_meth_size: the functions grow $f24 -> $f96 blocks with 4x the classes: sites depend on the class set"; exit 1; fi
