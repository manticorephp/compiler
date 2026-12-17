#!/usr/bin/env bash
# A class answering a method name through `__call` is an arm of that name's switch like a class declaring it, so it counts
# toward the method-name table's class threshold (MemoryAbi::MTAB_MIN_CLASSES; LowerClosures::cellLiveCount): two classes
# declaring `run` and ten answering it through `__call` (Laravel's Macroable classes answer every name) take the table.
# Measured: the largest helper 2388 bytes as a switch with an arm per `__call` body; 420 bytes through the table.
#   [MC=compiler] bash tests/native/mtab_call_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${MTAB_CALL_LIMIT:-1500}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'class R0 { public function run(int $x): string { return "r0:" . $x; } }'
  echo 'class R1 { public function run(int $x): string { return "r1:" . ($x * 2); } }'
  for i in $(seq 0 9); do echo "class M$i { public function __call(\$m, \$a) { return \"M$i:\$m:\" . count(\$a); } }"; done
  echo 'function go(mixed $o, int $x): string { return $o->run($x); }'
  echo 'function go2(mixed $o): string { return $o->run(7); }'
  printf '$all = [new R0(), new R1()'; for i in $(seq 0 9); do printf ', new M%s()' $i; done; echo '];'
  echo 'foreach ($all as $k => $o) { echo go($o, $k), " ", go2($o), "\n"; }'
  echo 'try { echo go(new ArrayObject([]), 1); } catch (Error $e) { echo $e->getMessage(), "\n"; }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL mtab_call_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL mtab_call_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(nm -n "$tmp/c" | php -r '
$prev = null; $pn = ""; $max = 0;
while (($l = fgets(STDIN)) !== false) {
    $p = preg_split("/\s+/", trim($l));
    if (count($p) < 3 || ($p[1] !== "t" && $p[1] !== "T")) continue;
    $a = hexdec($p[0]);
    if ($prev !== null && str_contains($pn, "__cellmm_")) { $max = max($max, $a - $prev); }
    $prev = $a; $pn = $p[2];
}
echo $max;')
if [ "$n" -gt "$limit" ]; then
  echo "FAIL mtab_call_size: largest cell method-call helper $n bytes (limit $limit): the __call classes keep the name a switch"
  exit 1
fi
echo "mtab_call_size: largest cell method-call helper $n bytes (limit $limit)"
