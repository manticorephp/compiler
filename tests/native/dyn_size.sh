#!/usr/bin/env bash
# Dynamic-property size guard (stdlib.md §75): a function with many `$o->$name = $v;` statements must lower to a few
# blocks, not to the whole program's (class, property) arms once per statement (each statement is a call of one shared
# helper per shape). The compile runs the forked lowering workers (NBE_PAR_MIN=0 -j 2) with NBE_WORKER_TRACE=1, whose
# `worker lowered <fn>: N blocks` lines give the size; the binary also runs against php's output.
#   [MC=compiler] bash tests/native/dyn_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_SIZE_LIMIT:-600}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in 0 1 2 3 4 5 6 7 8 9 10 11; do
    echo "class D$i { public int \$id$i = 0; public string \$name = ''; public ?array \$opts = null; public \$mixed = null; public ?D0 \$next = null; }"
  done
  cat <<'PHP'
function fill(array $objects, int $i, string $a, mixed $x, mixed $y, mixed $z): void
{
    $objects[$i]->$a = $x;
    $objects[$i]->$a = $y;
    $objects[$i]->$a = $z;
    $objects[$i]->$a = $x;
    $objects[$i]->$a = $y;
    $objects[$i]->$a = $z;
}
$o = [new D0, new D1, new D2];
fill($o, 1, 'name', 'a', 'b', 'c');
fill($o, 2, 'mixed', 1, 2.5, [3]);
fill($o, 0, 'id0', 7, 8, 9);
var_dump($o[1]->name, $o[2]->mixed, $o[0]->id0);
try {
    fill($o, 0, 'id0', 'x', 'y', 'z');
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
PHP
} > "$tmp/d.php"
php -d xdebug.mode=off "$tmp/d.php" > "$tmp/want" 2>&1
NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d.php" -o "$tmp/d" 2> "$tmp/trace" || { echo "FAIL dyn_size: compile"; tail -5 "$tmp/trace"; exit 1; }
"$tmp/d" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL dyn_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
blocks=$(/usr/bin/grep -v '__ndyn' "$tmp/trace" | sed -n 's/^worker lowered fill[^:]*: \([0-9]*\) blocks.*/\1/p' | head -1)
[ -n "$blocks" ] || { echo "FAIL dyn_size: no 'worker lowered fill' line (the worker path did not run)"; exit 1; }
if [ "$blocks" -gt "$limit" ]; then
  echo "FAIL dyn_size: fill lowers to $blocks blocks (limit $limit): a dynamic-name store is inlined per statement"
  exit 1
fi
echo "dyn_size: fill = $blocks blocks (limit $limit)"
