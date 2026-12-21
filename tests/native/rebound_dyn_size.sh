#!/usr/bin/env bash
# A rebound closure's `$this->$k` read / isset (the bound object's class known at run time only) calls the bound scope's
# shared dynamic-name helper, which sees every member and reads the property table, instead of lowering the switch over
# every class inline in the closure. 20 classes, two closures bound to each object.
# Measured: closures 23.1 + 35.8 KB, __text 385.7 KB; closures ~0.3 KB + one 2.8 KB helper, __text 328.8 KB.
#   [MC=compiler] bash tests/native/rebound_dyn_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${REBOUND_DYN_LIMIT:-12000}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in $(seq 0 19); do echo "class C$i { public \$a = $i; protected \$b = 'b$i'; private \$q$i = 1; public int \$t = $i; }"; done
  echo '$get = function (string $k) { return $this->$k; };'
  echo '$getB = function () { return $this->b; };'
  echo '$has = function (string $k) { return isset($this->$k); };'
  echo '$all = [];'
  for i in $(seq 0 19); do echo "\$all[] = new C$i();"; done
  echo 'foreach ($all as $i => $o) { $c = get_class($o); $g = Closure::bind($get, $o, $c); $gb = Closure::bind($getB, $o, $c); $h = Closure::bind($has, $o, $c);'
  echo '  echo $g("a"), $g("t"), $g("q$i"), $gb(), $h("b") ? "Y" : "N", $h("zz") ? "Y" : "N", "\n"; }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL rebound_dyn_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL rebound_dyn_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(nm -n "$tmp/c" | php -r '
$prev = null; $pn = ""; $sum = 0;
while (($l = fgets(STDIN)) !== false) {
    $p = preg_split("/\s+/", trim($l));
    if (count($p) < 3 || ($p[1] !== "t" && $p[1] !== "T")) continue;
    $a = hexdec($p[0]);
    if ($prev !== null && preg_match("/__closure_/", $pn)) { $sum += $a - $prev; }
    $prev = $a; $pn = $p[2];
}
echo $sum;')
if [ "$n" -gt "$limit" ]; then
  echo "FAIL rebound_dyn_size: closures and their helpers $n bytes (limit $limit): a rebound \$this->\$k lowers the class switch inline again"
  exit 1
fi
echo "rebound_dyn_size: closures and their helpers $n bytes (limit $limit)"
