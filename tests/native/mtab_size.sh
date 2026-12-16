#!/usr/bin/env bash
# Method-name table guard (docs/design/native/name-tables.md): a method call on a cell receiver goes through one shared
# helper per (name, argument types, result type) for every calling scope; the helper looks the class's row up in `nrt_mtab`
# (inline cache keyed by class and scope, the method's thunk) instead of switching over the classes. Before, each of the
# 13 calling scopes below had its own `__cellmm_` switches over the 25 classes declaring `run` (the protected `Hid::run`
# makes the name's visibility depend on the scope).
# Measured: switches (NBE_OFF=mtab) 25 helpers, 49.4 KB, __TEXT 240 KB; table 2 helpers, 1.9 KB, __TEXT 208 KB.
#   [MC=compiler] bash tests/native/mtab_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${MTAB_LIMIT:-4}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'abstract class Base { protected function inner(int $x): int { return $x + 1; } abstract public function run(int $x, string $s = "d"): string; }'
  echo 'class Hid { protected function run(int $x, string $s = "d"): string { return "hid"; } }'
  for i in $(seq 0 23); do echo "class Impl$i extends Base { public function run(int \$x, string \$s = 'd'): string { return 'i$i:' . \$this->inner(\$x * $i) . \$s; } }"; done
  for s in $(seq 0 11); do
    echo "class Caller$s { public static function go(mixed \$o, int \$x): string { return \$o->run(\$x) . \$o->run(\$x, 's$s'); } }"
  done
  echo 'function plain(mixed $o): string { return $o->run(7); }'
  echo '$all = [];'
  for i in $(seq 0 23); do echo "\$all[] = new Impl$i();"; done
  echo 'foreach ($all as $k => $o) {'
  for s in $(seq 0 11); do echo "  echo Caller$s::go(\$o, \$k), ' ';"; done
  echo '  echo plain($o), "\n";'
  echo '}'
  echo 'try { Caller0::go(new Caller1(), 1); } catch (Error $e) { echo $e->getMessage(), "\n"; }'
  echo 'try { $o = $all[0]; $o->inner(1); } catch (Error $e) { echo $e->getMessage(), "\n"; }'
  echo 'try { echo plain(new Hid()), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }'
  echo 'try { echo Caller3::go(new Hid(), 2), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL mtab_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL mtab_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(nm "$tmp/c" | grep -c ' [tT] .*cellmm_')
if [ "$n" -gt "$limit" ]; then
  echo "FAIL mtab_size: $n cell method-call helpers (limit $limit): the helpers are per calling scope again"
  exit 1
fi
echo "mtab_size: $n cell method-call helpers (limit $limit)"
