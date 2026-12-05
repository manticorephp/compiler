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

# Phase 1 of class-tables.md: classes that behave alike share one arm (stdlib.md §81). 24 ArrayAccess classes share one
# implementation (one arm per site, not 24), 30 classes with the same non-public property share one `vis` arm per
# visibility (the Error names the object's class from its class id) and one isset / unset / untyped-store arm. Old keys:
# one arm per class: `share` + `vis` lower to 3 551 blocks, 2 052 after (limit 2 800).
share_limit=${ARM_SHARE_LIMIT:-2800}
{
  echo '<?php'
  echo 'abstract class Box implements ArrayAccess { public function offsetGet(mixed $k): mixed { return static::class . $k; } public function offsetExists(mixed $k): bool { return true; } public function offsetSet(mixed $k, mixed $v): void {} public function offsetUnset(mixed $k): void {} }'
  for i in $(seq 0 23); do echo "final class B$i extends Box {}"; done
  for i in $(seq 0 29); do echo "class V$i { private \$p = $i; protected \$q = $i; public \$r = $i; }"; done
  cat <<'PHP'
function share(mixed $o, mixed $p): string
{
    $s = $o['a'] . $p['b'] . $o['c'] . $p['d'];
    $s .= isset($o['e']) ? 'y' : 'n';
    $s .= $o['f'] ?? 'z';
    $o['g'] = 1;
    unset($o['h']);
    return $s;
}
function vis(mixed $o): string
{
    $s = '';
    try { $s .= $o->p; } catch (Error $e) { $s .= $e->getMessage(); }
    try { $s .= $o->q; } catch (Error $e) { $s .= $e->getMessage(); }
    try { $o->p = 1; } catch (Error $e) { $s .= $e->getMessage(); }
    try { $o->q = 1; } catch (Error $e) { $s .= $e->getMessage(); }
    try { unset($o->p); } catch (Error $e) { $s .= $e->getMessage(); }
    $s .= isset($o->p) ? 'y' : 'n';
    $s .= isset($o->q) ? 'y' : 'n';
    $o->r = 5;
    unset($o->r);
    return $s . ($o->r ?? 'unset');
}
$a = [new B0, new B7, new B23];
foreach ($a as $o) {
    echo share($o, $a[1]), "\n";
}
$v = [];
for ($i = 0; $i < 30; $i++) {
    $c = "V$i";
    $v[] = new $c;
}
foreach ([0, 13, 29] as $i) {
    echo vis($v[$i]), "\n";
}
PHP
} > "$tmp/s.php"
php -d xdebug.mode=off "$tmp/s.php" > "$tmp/swant" 2>&1
NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/s.php" -o "$tmp/s" 2> "$tmp/strace" || { echo "FAIL arm_size: share compile"; tail -5 "$tmp/strace"; exit 1; }
"$tmp/s" > "$tmp/sgot" 2>&1
diff -q "$tmp/sgot" "$tmp/swant" > /dev/null || { echo "FAIL arm_size: share output differs from php"; diff "$tmp/sgot" "$tmp/swant" | head -5; exit 1; }
sblocks=0
for fn in share vis; do
  n=$(/usr/bin/grep -v '__ndyn' "$tmp/strace" | sed -n "s/^worker lowered $fn[^:]*: \([0-9]*\) blocks.*/\1/p" | head -1)
  [ -n "$n" ] || { echo "FAIL arm_size: no 'worker lowered $fn' line"; exit 1; }
  sblocks=$((sblocks + n))
done
if [ "$sblocks" -gt "$share_limit" ]; then echo "FAIL arm_size: share + vis lower to $sblocks blocks (limit $share_limit): classes that behave alike do not share an arm"; exit 1; fi
echo "arm_size: share + vis = $sblocks blocks (limit $share_limit)"
