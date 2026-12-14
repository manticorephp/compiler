#!/usr/bin/env bash
# Rebound-`$this` dynamic store guard: `$this->$k = $v` in a closure that is bound to an object of another class
# (Symfony's attribute hydration) goes through a shared out-of-line store helper, so the closure no longer lowers to an arm
# per (class, name) of the whole program. N classes and 10 binding closures: the closures' lowered blocks must not grow with N.
#   [MC=compiler] bash tests/native/dyn_rebound_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_REBOUND_LIMIT:-600}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  for i in $(seq 0 $(($1 - 1))); do
    echo "class C$i { public ?string \$p0_$i = null; public \$u1_$i = 1; public int \$name = $i; public \$shared = $i; private \$v5_$i = 3; }"
  done
  echo "#[AllowDynamicProperties] class Host { public function __construct(public string \$name = \"host\") {} }"
  echo 'class Maker {'
  for j in $(seq 0 9); do
    echo "public function mk$j() { return function (string \$k, \$v) { \$this->\$k = \$v; return \$this; }; }"
  done
  echo '}'
  echo '$mk = new Maker; $all = ['
  for i in $(seq 0 $(($1 - 1))); do echo "new C$i,"; done
  echo '];'
  echo 'foreach ([0, 1, 9] as $j) { $f = Closure::bind($mk->{"mk$j"}(), $all[$j], get_class($all[$j])); echo $f("shared", $j + 100)->shared, "\n"; }'
  echo '$h = Closure::bind($mk->mk3(), new Host, Host::class); $h("name", "x"); $h("dyn", 5); var_dump($h("name", "y"));'
}
total() {
  gen "$1" > "$tmp/d$1.php"
  php -d xdebug.mode=off "$tmp/d$1.php" > "$tmp/want$1" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d$1.php" -o "$tmp/d$1" 2> "$tmp/trace$1" || { echo "FAIL dyn_rebound_size: compile $1"; tail -5 "$tmp/trace$1"; exit 1; }
  "$tmp/d$1" > "$tmp/got$1" 2>&1
  diff -q "$tmp/got$1" "$tmp/want$1" > /dev/null || { echo "FAIL dyn_rebound_size: output differs from php ($1 classes)"; diff "$tmp/got$1" "$tmp/want$1" | head -5; exit 1; }
  LC_ALL=C /usr/bin/grep -aE '^worker lowered __closure_[0-9]+:' "$tmp/trace$1" | LC_ALL=C awk '{split($0, a, ": "); split(a[2], b, " "); t += b[1]} END {print t + 0}'
}
small=$(total 20)
big=$(total 160)
[ "$big" -gt 0 ] || { echo "FAIL dyn_rebound_size: no worker line (the worker path did not run)"; exit 1; }
if [ "$big" -gt "$limit" ] || [ "$big" -gt $((small * 12 / 10 + 50)) ]; then
  echo "FAIL dyn_rebound_size: the binding closures are $small blocks at 20 classes and $big at 160 (limit $limit, growth 1.2x): arms are per class again"
  exit 1
fi
echo "dyn_rebound_size: $small -> $big blocks (limit $limit)"
