#!/usr/bin/env bash
# Cell-receiver property read guard (class-tables.md phase 5): `$o->name` on an untyped receiver whose name many classes
# declare goes through one shared out-of-line helper per name and scope, so a site no longer lowers to an arm per class.
# N classes declaring `shared` / `name` (typed, untyped, hooked, magic) and 50 reading functions: the lowered blocks of
# the functions themselves must stay under a bound that does not grow with N.
#   [MC=compiler] bash tests/native/prop_read_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${PROP_READ_LIMIT:-3500}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  echo 'abstract class HB { public string $name = "b"; }'
  for i in $(seq 0 $(($1 - 1))); do
    m=
    [ $((i % 17)) -eq 0 ] && m=' public function __get($k) { return "m$k"; }'
    pad=; for k in $(seq 1 $((i % 40))); do pad="$pad public \$pad$k = 0;"; done
    echo "class C$i extends HB { $pad protected string \$prot = 'p'; public \$shared = $i; public ?string \$p0_$i = null; public string \$name = 'n$i'; public string \$h4 { get => 'h$i'; } private int \$v5 = 3;$m }"
  done
  for j in $(seq 0 9); do
    echo "function rb$j(\$o) { return \\Closure::bind(function () { return \$this->shared . \$this->prot . \$this->name . \$this->prot; }, \$o, HB::class)(); }"
    echo "function rs$j(\$o) { return \$o->shared; } function rn$j(\$o) { return \$o->name; } function rh$j(\$o) { return \$o->h4; } function rq$j(\$o) { return \$o->shared ?? 'd'; }"
  done
  echo '$all = ['; for i in $(seq 0 $(($1 - 1))); do echo "new C$i,"; done; echo '];'
  echo 'foreach ([new C1, new C2, new C17] as $o) { echo rs0($o), rn1($o), rh2($o), rq3($o), rb4($o), "\n"; }'
}
total() {
  gen "$1" > "$tmp/d$1.php"
  php -d xdebug.mode=off "$tmp/d$1.php" > "$tmp/want$1" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d$1.php" -o "$tmp/d$1" 2> "$tmp/trace$1" || { echo "FAIL prop_read_size: compile $1"; tail -5 "$tmp/trace$1"; exit 1; }
  "$tmp/d$1" > "$tmp/got$1" 2>&1
  diff -q "$tmp/got$1" "$tmp/want$1" > /dev/null || { echo "FAIL prop_read_size: output differs from php ($1 classes)"; diff "$tmp/got$1" "$tmp/want$1" | head -5; exit 1; }
  LC_ALL=C /usr/bin/grep -aE '^worker lowered (rs|rn|rh|rq|rb|__closure_)[0-9]*[:$]' "$tmp/trace$1" | LC_ALL=C awk '{split($0, a, ": "); split(a[2], b, " "); t += b[1]} END {print t + 0}'
}
small=$(total 20)
big=$(total 160)
[ "$big" -gt 0 ] || { echo "FAIL prop_read_size: no worker line (the worker path did not run)"; exit 1; }
if [ "$big" -gt "$limit" ] || [ "$big" -gt $((small * 12 / 10 + 50)) ]; then
  echo "FAIL prop_read_size: the 50 reading functions are $small blocks at 20 classes and $big at 160 (limit $limit, growth 1.2x): arms are per class again"
  exit 1
fi
echo "prop_read_size: $small -> $big blocks (limit $limit)"
