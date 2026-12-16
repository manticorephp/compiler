#!/usr/bin/env bash
# Property-name table guard (docs/design/native/name-tables.md, stage 2): `$o->$name` read / quiet read / isset / store /
# unset over a cell receiver goes through shared helpers whose body reads `nrt_ptab` (class id, name -> row) instead of
# switching over every class and every name. 30 classes x 6 names, read from global code and 6 class scopes (the private
# `Hid::$k3` makes the reads per scope).
# Measured: switches (NBE_OFF=ptab) 29 helpers 904.9 KB; table 29 helpers 70.0 KB.
#   [MC=compiler] bash tests/native/ptab_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${PTAB_LIMIT:-80000}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'class Hid { private $k3 = 0; public $k0 = "h"; public $k2 = null; }'
  for i in $(seq 0 29); do echo "class C$i { public \$k0 = $i; public int \$k1 = $i; public ?string \$k2 = 's$i'; protected \$k3 = $i; public array \$k4 = [$i]; public \$k5$i = $i; }"; done
  for s in $(seq 0 5); do
    echo "class S$s extends C$s { public static function go(mixed \$o, string \$n): string { \$o->\$n = \$o->\$n ?? 1; \$r = isset(\$o->\$n) ? 'Y' : 'N'; return \$r . var_export(\$o->\$n, true); }"
    echo "  public static function del(mixed \$o, string \$n): void { unset(\$o->\$n); } }"
  done
  echo 'function g(mixed $o, string $n): string { $o->$n = $o->$n ?? 2; return (isset($o->$n) ? "Y" : "N") . var_export($o->$n, true); }'
  echo 'function gd(mixed $o, string $n): void { unset($o->$n); }'
  echo '$all = [new Hid()];'
  for i in $(seq 0 29); do echo "\$all[] = new C$i();"; done
  echo 'foreach ($all as $o) { foreach (["k0", "k2"] as $n) { echo g($o, $n);'
  for s in $(seq 0 5); do echo "  echo S$s::go(\$o, \$n);"; done
  echo '  } echo "\n"; }'
  echo 'foreach ($all as $o) { gd($o, "k0"); S1::del($o, "k2"); echo isset($o->k0) ? 1 : 0; } echo "\n";'
  echo 'try { echo g(new C1(), "k3"); } catch (Error $e) { echo $e->getMessage(), "\n"; }'
  echo 'try { echo S2::go(new C1(), "k3"), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL ptab_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL ptab_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
# bytes of the dynamic-name helpers: each symbol's size is the next symbol's address minus its own
n=$(nm -n "$tmp/c" | php -r '
$prev = null; $pn = ""; $sum = 0; $cnt = 0;
while (($l = fgets(STDIN)) !== false) {
    $p = preg_split("/\s+/", trim($l));
    if (count($p) < 3 || ($p[1] !== "t" && $p[1] !== "T")) continue;
    $a = hexdec($p[0]);
    if ($prev !== null && preg_match("/__cellp_[RD]|__ndyn/", $pn)) { $sum += $a - $prev; $cnt++; }
    $prev = $a; $pn = $p[2];
}
echo $cnt, " ", $sum;')
set -- $n
if [ "$2" -gt "$limit" ]; then
  echo "FAIL ptab_size: $1 dynamic-name helpers, $2 bytes (limit $limit): the helpers switch over the classes again"
  exit 1
fi
echo "ptab_size: $1 dynamic-name helpers, $2 bytes (limit $limit)"
