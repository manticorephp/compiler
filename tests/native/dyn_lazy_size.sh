#!/usr/bin/env bash
# Lazy-ghost store arms (stdlib.md §86): a program that makes lazy ghosts tracks every typed property, and a dynamic-name
# store arm of a lazy holder used to be one arm per CLASS (the sig kept the class). N subclasses that inherit the same typed
# slots now share the arm of the declaring class: the helper must not grow with N.
#   [MC=compiler] bash tests/native/dyn_lazy_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_LAZY_LIMIT:-6000}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'class B { public string $name = ""; public int $n = 0; public ?array $opts = null; public ?B $next = null; public float $f = 0.0; }'
  for i in $(seq 0 59); do echo "class S$i extends B { }"; done
  echo 'function setIt(object $o, string $k, mixed $v): void { $o->$k = $v; }'
  echo '$g = (new ReflectionClass(B::class))->newLazyGhost(function (B $o) { echo "init\n"; $o->n = 1; });'
  echo 'setIt($g, "name", "x"); var_dump($g->name, $g->n);'
  echo '$all = ['
  for i in $(seq 0 59); do echo "new S$i,"; done
  echo ']; foreach ($all as $k => $o) { setIt($o, "n", $k); setIt($o, "name", "n$k"); } var_dump($all[59]->n, $all[7]->name);'
  echo 'try { setIt($all[3], "n", "x"); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }'
} > "$tmp/d.php"
php -d xdebug.mode=off "$tmp/d.php" > "$tmp/want" 2>&1
NBE_ROUNDS=2 NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d.php" -o "$tmp/d" 2> "$tmp/trace" || { echo "FAIL dyn_lazy_size: compile"; tail -5 "$tmp/trace"; exit 1; }
"$tmp/d" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL dyn_lazy_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
n=$(LC_ALL=C /usr/bin/grep -a '^worker lowered .*__ndyn' "$tmp/trace" | LC_ALL=C awk '{split($0, a, ": "); split(a[2], b, " "); t += b[1]} END {print t + 0}')
[ "$n" -gt 0 ] || { echo "FAIL dyn_lazy_size: no helper line (the worker path did not run)"; exit 1; }
if [ "$n" -gt "$limit" ]; then
  echo "FAIL dyn_lazy_size: the store helper is $n blocks for 60 subclasses of one lazy holder (limit $limit): arms are per class again"
  exit 1
fi
echo "dyn_lazy_size: $n blocks (limit $limit)"
