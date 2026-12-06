#!/usr/bin/env bash
# Cell foreach guard (stdlib.md §84, class-tables.md phase C): a `foreach` over a `mixed` subject lowers its body ONCE for the
# Iterator protocol (an Iterator, an IteratorAggregate, a nested aggregate: one run-time unwrap) and once for the array / plain object
# walk, however many iterator kinds and classes the program has; a function's size does not grow with the class count.
# Measured (12 functions): old per-kind bodies + class-set protocol arms 10 668 blocks at 24 classes, 27 216 at 96; one body + shared
# protocol helpers 2 724 at both.
#   [MC=compiler] bash tests/native/cell_share_foreach_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
fn_limit=${CELL_FE_FN_LIMIT:-3300}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() { # gen M CLASSES
  local M=$1 NC=$2
  echo '<?php'
  for i in $(seq 0 $((NC-1))); do
    echo "class It$i implements Iterator { private int \$p = 0; public function current(): mixed { return \$this->p . 'c$i'; } public function key(): mixed { return \$this->p; } public function next(): void { \$this->p++; } public function rewind(): void { \$this->p = 0; } public function valid(): bool { return \$this->p < 2; } }"
    echo "class Ag$i implements IteratorAggregate { public function getIterator(): Traversable { return new It$i; } }"
  done
  echo 'class Pl { public $a = 1; public $b = 2; }'
  for i in $(seq 0 $((M-1))); do
    cat <<PHP
function f$i(mixed \$x): string { \$r = ''; foreach (\$x as \$k => \$v) { if (\$k === 7) { continue; } \$r .= \$k . ':' . (is_scalar(\$v) ? \$v : 'o') . ($i % 3 === 0 ? 'x' : 'y') . ','; if (strlen(\$r) > 99) { break; } } return \$r; }
PHP
  done
  echo -n '$a = [[1, 2], new Pl, '; for i in $(seq 0 $((NC-1))); do echo -n "new It$i, new Ag$i, "; done; echo '];'
  echo 'foreach ($a as $o) {'
  for i in $(seq 0 $((M-1))); do echo "  echo f$i(\$o), \"\\n\";"; done
  echo '}'
}
run() { # run NC -> prints "<function blocks>"
  local NC=$1 M=12
  gen $M $NC > "$tmp/c$NC.php"
  php -d xdebug.mode=off "$tmp/c$NC.php" > "$tmp/c$NC.want" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/c$NC.php" -o "$tmp/c$NC" 2> "$tmp/c$NC.trace" || { echo "FAIL cell_share_foreach_size: compile ($NC classes)"; tail -5 "$tmp/c$NC.trace"; exit 1; }
  "$tmp/c$NC" > "$tmp/c$NC.got" 2>&1
  cmp -s "$tmp/c$NC.got" "$tmp/c$NC.want" || { echo "FAIL cell_share_foreach_size: output differs from php ($NC classes)"; diff "$tmp/c$NC.got" "$tmp/c$NC.want" | head -5; exit 1; }
  local f=0
  for i in $(seq 0 $((M-1))); do
    n=$(sed -n "s/^worker lowered f$i: \([0-9]*\) blocks.*/\1/p" "$tmp/c$NC.trace" | head -1)
    [ -n "$n" ] || { echo "FAIL cell_share_foreach_size: no 'worker lowered f$i' line (the worker path did not run)"; exit 1; }
    f=$((f + n))
  done
  echo "$f"
}
f24=$(run 24)
f96=$(run 96)
case "$f24$f96" in *FAIL*|'') echo "$f24"; echo "$f96"; exit 1 ;; esac
echo "cell_share_foreach_size: 24 classes: functions $f24 blocks (limit $fn_limit); 96 classes: $f96"
if [ "$f24" -gt "$fn_limit" ]; then echo "FAIL cell_share_foreach_size: the functions lower to $f24 blocks (limit $fn_limit): the loop body is lowered per iterator kind"; exit 1; fi
if [ $((f96 * 10)) -gt $((f24 * 12)) ]; then echo "FAIL cell_share_foreach_size: the functions grow $f24 -> $f96 blocks with 4x the classes"; exit 1; fi
