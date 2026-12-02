#!/usr/bin/env bash
# Cell-switch size guard (stdlib.md §76): the arms of one cell-receiver switch are alternatives, so the n-th held
# `offsetGet` / `__get` result of every arm shares one slot (a slot per arm was dropped at every exit of the function:
# `probe` below is 24 classes x 8 reads, 540 blocks before, 444 after), and a dynamic-name reference store inside a `try` / `finally` is outlined like one outside
# it (`pstore`: it was inlined, ~1k blocks per site in this program, millions in symfony-app). The compile runs the
# forked lowering workers (NBE_PAR_MIN=0 -j 2) with NBE_WORKER_TRACE=1; the binary also runs against php's output.
#   [MC=compiler] bash tests/native/arm_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
probe_limit=${ARM_PROBE_LIMIT:-500}
pstore_limit=${ARM_PSTORE_LIMIT:-100}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in $(seq 0 23); do
    echo "class A$i implements ArrayAccess { public \$mixed = null; public function offsetGet(mixed \$k): mixed { return \$k . '$i'; } public function offsetExists(mixed \$k): bool { return true; } public function offsetSet(mixed \$k, mixed \$v): void {} public function offsetUnset(mixed \$k): void {} }"
  done
  cat <<'PHP'
function probe(mixed $o, mixed $p): int
{
    $x = $o['a'] . $p['b'];
    $y = $o['c'] . $p['d'];
    $z = $o['e'] . $p['f'];
    $w = $o['g'] . $p['h'];
    return strlen($x . $y . $z . $w);
}
function pstore(mixed $o, string $n, mixed $v, array &$refs, int $k): void
{
    try {
        $o->$n = &$refs[-$k];
    } finally {
        $v = null;
    }
}
$a = [new A0, new A5, new A23];
foreach ($a as $o) {
    echo probe($o, $a[1]), "\n";
}
$r = [1 => 1, 2 => 2];
pstore($a[0], 'mixed', 1, $r, 1);
echo "ok\n";
PHP
} > "$tmp/a.php"
php -d xdebug.mode=off "$tmp/a.php" > "$tmp/want" 2>&1
NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/a.php" -o "$tmp/a" 2> "$tmp/trace" || { echo "FAIL arm_size: compile"; tail -5 "$tmp/trace"; exit 1; }
"$tmp/a" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL arm_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
size() { /usr/bin/grep -v '__ndyn' "$tmp/trace" | sed -n "s/^worker lowered $1[^:]*: \([0-9]*\) blocks.*/\1/p" | head -1; }
probe=$(size probe)
pstore=$(size pstore)
[ -n "$probe" ] && [ -n "$pstore" ] || { echo "FAIL arm_size: no 'worker lowered' line (the worker path did not run)"; exit 1; }
if [ "$probe" -gt "$probe_limit" ]; then echo "FAIL arm_size: probe lowers to $probe blocks (limit $probe_limit): held results are not shared between the arms of a switch"; exit 1; fi
if [ "$pstore" -gt "$pstore_limit" ]; then echo "FAIL arm_size: pstore lowers to $pstore blocks (limit $pstore_limit): a dynamic store inside try is inlined"; exit 1; fi
echo "arm_size: probe = $probe blocks (limit $probe_limit), pstore = $pstore (limit $pstore_limit)"
