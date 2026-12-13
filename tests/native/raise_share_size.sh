#!/usr/bin/env bash
# Shared raise guard: the dynamic-read helper has an Error arm per name (a private property: "Cannot access private
# property C::$p"). The message build and throw are one block per line, so an arm costs a few ops, not a whole raise.
#   [MC=compiler] bash tests/native/raise_share_size.sh
# Measured (ops per name in the helper): inline raises 35, shared block 23.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${RAISE_SHARE_LIMIT:-28}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  for i in $(seq 0 $(($1 - 1))); do echo "class C$i { private \$v$i = $i; public \$w = 1; }"; done
  echo '$all = [];'
  for i in $(seq 0 $(($1 - 1))); do echo "\$all[] = new C$i;"; done
  echo 'function rd(mixed $o, string $n) { return $o->$n; }'
  echo "foreach ([['C0', new C0], ['C1', new C1]] as [\$c, \$o]) { foreach (['v0', 'v1', 'w'] as \$n) { try { echo rd(\$o, \$n), \"\\n\"; } catch (Error \$e) { echo \$e->getMessage(), ' ', \$e->getLine(), \"\\n\"; } } }"
}
ops() {
  gen "$1" > "$tmp/r$1.php"
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/r$1.php" -o "$tmp/r$1" 2> "$tmp/trace$1" || { echo "FAIL raise_share_size: compile $1"; tail -5 "$tmp/trace$1"; exit 1; }
  "$tmp/r$1" > "$tmp/got$1" 2>&1
  LC_ALL=C /usr/bin/grep -aE '^worker lowered [^:]*__cellp_R_' "$tmp/trace$1" | LC_ALL=C sed 's/.* blocks, \([0-9]*\) ops.*/\1/' | awk '{t += $1} END {print t + 0}'
}
small=$(ops 40)
big=$(ops 200)
# (php throws for v0 / v1 of the class that declares it; the other class's is an undeclared name: Manticore throws too)
want=$'Cannot access private property C0::$v0\nUndefined property: C0::$v1\n1\nUndefined property: C1::$v0\nCannot access private property C1::$v1\n1'
[ "$(sed 's/ [0-9]*$//' "$tmp/got200")" = "$want" ] || { echo "FAIL raise_share_size: wrong output"; cat "$tmp/got200"; exit 1; }
[ "$big" -gt 0 ] || { echo "FAIL raise_share_size: no helper line (the worker path did not run)"; exit 1; }
per=$(((big - small) / 160))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL raise_share_size: $per ops per name in the dynamic-read helper (limit $limit): raises are inline per arm again"
  exit 1
fi
echo "raise_share_size: $small -> $big ops, $per per name (limit $limit)"
