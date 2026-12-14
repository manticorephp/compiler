#!/usr/bin/env bash
# Dynamic-name read guard (class-tables.md phase 5): `$o->$n`, `isset($o->$n)` and `$o->$n ?? d` on an untyped receiver go
# through shared out-of-line helpers (one per shape and scope), so a site no longer lowers to an arm per (class, name) of the
# whole program. N classes with typed / untyped / readonly / hooked / private / magic members and a shared interface, and
# 30 reading functions: the lowered blocks of the functions themselves must stay under a bound that does not grow with N.
#   [MC=compiler] bash tests/native/dyn_read_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_READ_LIMIT:-600}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  echo 'interface HI {} abstract class HB implements HI { public string $name = "b"; }'
  for i in $(seq 0 $(($1 - 1))); do
    m=
    [ $((i % 17)) -eq 0 ] && m=' public function __get($k) { return "m$k"; } public function __isset($k) { return true; }'
    echo "class C$i extends HB { public ?string \$p0_$i = null; public \$u1_$i = 1; public readonly int \$r2_$i; protected int \$q3_$i = 2; public string \$h4_$i { get => 'h'; } private \$v5_$i = 3; public string \$name = 'n$i'; public \$shared = $i; public function __construct() { \$this->r2_$i = 1; }$m }"
  done
  for j in $(seq 0 9); do
    echo "function rd$j(\$o, string \$n) { return \$o->\$n; } function is$j(\$o, string \$n): bool { return isset(\$o->\$n); } function co$j(\$o, string \$n) { return \$o->\$n ?? 'd'; }"
    echo "function rdu$j(\$o, \$n) { return \$o->\$n; } function isu$j(\$o, \$n): bool { return isset(\$o->\$n); } function cou$j(\$o, \$n) { return \$o->\$n ?? 'd'; }"
    echo "function rdt$j(HB \$o, string \$n) { return \$o->\$n; } function ist$j(HB \$o, string \$n): bool { return isset(\$o->\$n); } function cot$j(HB \$o, string \$n) { return \$o->\$n ?? 'd'; }"
  done
  echo '$all = ['; for i in $(seq 0 $(($1 - 1))); do echo "new C$i,"; done; echo '];'
  echo 'foreach ([new C1, new C2, new C17] as $o) { foreach (["name", "shared", "zz", "q3_1", "r2_2"] as $k) {'
  echo '  try { $r = isset($o->$k) ? var_export(rd0($o, $k), true) : "-"; } catch (Throwable $e) { $r = "!" . $e->getMessage(); } echo $r, isset($o->$k) ? "Y" : "N", co9($o, $k) === "d" ? "D" : "-", is5($o, $k) ? "T" : "F", isu5($o, $k) ? "T" : "F", cou9($o, $k) === "d" ? "D" : "-", isset($o->$k) ? var_export(rdu0($o, $k), true) : "-", isset($o->$k) ? var_export(rdt0($o, $k), true) : "-", ist5($o, $k) ? "T" : "F", cot9($o, $k) === "d" ? "D" : "-", "\n"; } }'
}
total() {
  gen "$1" > "$tmp/d$1.php"
  php -d xdebug.mode=off "$tmp/d$1.php" > "$tmp/want$1" 2>&1
  NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d$1.php" -o "$tmp/d$1" 2> "$tmp/trace$1" || { echo "FAIL dyn_read_size: compile $1"; tail -5 "$tmp/trace$1"; exit 1; }
  "$tmp/d$1" > "$tmp/got$1" 2>&1
  diff -q "$tmp/got$1" "$tmp/want$1" > /dev/null || { echo "FAIL dyn_read_size: output differs from php ($1 classes)"; diff "$tmp/got$1" "$tmp/want$1" | head -5; exit 1; }
  # the bodies of the reading functions (not the shared helpers: those hold the one switch)
  LC_ALL=C /usr/bin/grep -aE '^worker lowered (rd|is|co|rdu|isu|cou|rdt|ist|cot)[0-9]*:' "$tmp/trace$1" | LC_ALL=C awk '{split($0, a, ": "); split(a[2], b, " "); t += b[1]} END {print t + 0}'
}
small=$(total 20)
big=$(total 160)
[ "$big" -gt 0 ] || { echo "FAIL dyn_read_size: no worker line (the worker path did not run)"; exit 1; }
if [ "$big" -gt "$limit" ] || [ "$big" -gt $((small * 12 / 10 + 50)) ]; then
  echo "FAIL dyn_read_size: the 45 reading functions are $small blocks at 20 classes and $big at 160 (limit $limit, growth 1.2x): arms are per class again"
  exit 1
fi
echo "dyn_read_size: $small -> $big blocks (limit $limit)"
