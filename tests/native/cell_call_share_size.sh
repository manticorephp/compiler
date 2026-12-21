#!/usr/bin/env bash
# Shared `__call` arm guard: a method call on a cell receiver has one arm per `__call` body of the program's classes; the
# argument array `[$name, [args]]` is built once for all of them, so a class with its own `__call` costs a compare and
# a call, not an argument array build (Laravel's per-model `__call` copies in every `__cellmm_` helper).
# The compile runs the forked lowering workers (NBE_PAR_MIN=0 -j 2) with NBE_WORKER_TRACE=1.
#   [MC=compiler] bash tests/native/cell_call_share_size.sh
# Measured (ops per `__call` class at the two call sites): an array per arm 153, one shared array 59.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${CELL_CALL_LIMIT:-90}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  for i in $(seq 0 $(($1 - 1))); do
    echo "class C$i { public function __call(\$n, \$a) { return 'c$i:' . \$n . '(' . implode(',', \$a) . ')'; } }"
  done
  echo 'class D { public function foo(int $x, string $s, int $y): string { return "D:$x$s$y"; } public function bar(string $a, string $b): void { echo "D:bar$a$b\n"; } }'
  echo 'class E { }'
  echo 'function f(mixed $o, int $x, string $s): mixed { return $o->foo($x, $s, $x + 1); }'
  echo 'function g(mixed $o, string $s): void { $o->bar($s, strtoupper($s)); }'
  echo '$all = [new D];'
  for i in $(seq 0 $(($1 - 1))); do echo "\$all[] = new C$i;"; done
  echo 'foreach ($all as $o) { echo f($o, 1, "a"), "\n"; g($o, "q"); }'
  echo 'try { f(new E, 1, "a"); } catch (Error $e) { echo $e->getMessage(), "\n"; }'
}
ops() {
  gen "$1" > "$tmp/c$1.php"
  php -d xdebug.mode=off "$tmp/c$1.php" > "$tmp/want$1" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/c$1.php" -o "$tmp/c$1" 2> "$tmp/trace$1" || { echo "FAIL cell_call_share_size: compile $1"; tail -5 "$tmp/trace$1"; exit 1; }
  "$tmp/c$1" > "$tmp/got$1" 2>&1
  cmp -s "$tmp/want$1" "$tmp/got$1" || { echo "FAIL cell_call_share_size: output differs from php ($1 classes)" >&2; diff "$tmp/want$1" "$tmp/got$1" | head -10 >&2; exit 1; }
  LC_ALL=C /usr/bin/grep -aE '^worker lowered ([fg]|[^:]*__cellmm_[^:]*):' "$tmp/trace$1" | LC_ALL=C sed 's/.* blocks, \([0-9]*\) ops.*/\1/' | awk '{t += $1} END {print t + 0}'
}
small=$(ops 10) || exit 1
big=$(ops 50) || exit 1
[ "$big" -gt 0 ] || { echo "FAIL cell_call_share_size: no call-site line (the worker path did not run)"; exit 1; }
per=$(((big - small) / 40))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL cell_call_share_size: $per ops per __call class at the call sites (limit $limit): each arm builds the argument array again"
  exit 1
fi
echo "cell_call_share_size: $small -> $big ops, $per per __call class (limit $limit)"
