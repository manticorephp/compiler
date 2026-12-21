#!/usr/bin/env bash
# Object compare guard: `nrt_ocmp_in` (`==` / `<=>` of two objects of one class) finds a plain class's property
# layout by binary search and walks it in one loop, not one inline arm per class with every property unrolled.
# Bytes of `nrt_ocmp_in` per compared class, from its symbol size; output against php.
#   [MC=compiler] bash tests/native/ocmp_size.sh
# Measured (bytes per class, 7 properties): inline arms 1222, table 0.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${OCMP_CLASS_LIMIT:-200}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  echo 'class Inner { public function __construct(public int $v = 0) {} }'
  local c
  for c in $(seq 0 $(($1 - 1))); do
    echo "class Rec$c { public int \$i = 0; public string \$s = ''; public float \$f = 0.0; public bool \$b = false; public array \$a = []; public ?Inner \$o = null; public int \$late; }"
  done
  echo 'function mk(string $c, int $i, string $s, float $f, bool $b, array $a, ?Inner $o, ?int $late): object {'
  echo '  $r = new $c(); $r->i = $i; $r->s = $s; $r->f = $f; $r->b = $b; $r->a = $a; $r->o = $o; if ($late !== null) { $r->late = $late; } return $r; }'
  echo 'function show(object $x, object $y): void { echo var_export($x == $y, true), " ", $x <=> $y, "\n"; }'
  echo "foreach (['Rec0', 'Rec$(($1 - 1))'] as \$c) {"
  echo '  $base = mk($c, 1, "a", 1.5, true, [1, 2], new Inner(3), 7);'
  echo '  show($base, mk($c, 1, "a", 1.5, true, [1, 2], new Inner(3), 7));'
  echo '  show($base, mk($c, 2, "a", 1.5, true, [1, 2], new Inner(3), 7));'
  echo '  show($base, mk($c, 1, "b", 1.5, true, [1, 2], new Inner(3), 7));'
  echo '  show($base, mk($c, 1, "a", 0.5, true, [1, 2], new Inner(3), 7));'
  echo '  show($base, mk($c, 1, "a", 1.5, false, [1, 2], new Inner(3), 7));'
  echo '  show($base, mk($c, 1, "a", 1.5, true, [1, 3], new Inner(3), 7));'
  echo '  show($base, mk($c, 1, "a", 1.5, true, [1, 2], new Inner(4), 7));'
  echo '  show($base, mk($c, 1, "a", 1.5, true, [1, 2], null, 7));'
  echo '  show(mk($c, 1, "a", 1.5, true, [], null, 7), mk($c, 1, "a", 1.5, true, [], null, 7));'
  echo '  show($base, mk($c, 1, "a", 1.5, true, [1, 2], new Inner(3), 8));'
  echo '  show($base, mk($c, 1, "a", 1.5, true, [1, 2], new Inner(3), null));'
  echo '  show(mk($c, 1, "a", 1.5, true, [1, 2], null, null), mk($c, 1, "a", 1.5, true, [1, 2], null, null));'
  echo '  show(mk($c, 1, "a", 1.5, true, [1, 2], null, null), mk($c, 2, "a", 1.5, true, [1, 2], null, null));'
  echo '}'
  echo 'show(new Rec0(), new Inner());'
}
bytes() {
  gen "$1" > "$tmp/c$1.php"
  php -d xdebug.mode=off "$tmp/c$1.php" > "$tmp/want$1" 2>&1
  "$mc" compile --backend=native --quiet "$tmp/c$1.php" -o "$tmp/c$1" > "$tmp/log$1" 2>&1 || { echo "FAIL ocmp_size: compile $1" >&2; tail -5 "$tmp/log$1" >&2; exit 1; }
  "$tmp/c$1" > "$tmp/got$1" 2>&1
  cmp -s "$tmp/want$1" "$tmp/got$1" || { echo "FAIL ocmp_size: output differs from php ($1 classes)" >&2; diff "$tmp/want$1" "$tmp/got$1" | head -10 >&2; exit 1; }
  nm -n "$tmp/c$1" | php -r '$t = 0; $p = null; while (($l = fgets(STDIN)) !== false) { $f = explode(" ", trim($l)); if (count($f) < 3) continue; $a = hexdec($f[0]); if ($p !== null) { $t += $a - $p; $p = null; } if ($f[2] === "_nrt_ocmp_in") $p = $a; } echo $t, "\n";'
}
small=$(bytes 4) || exit 1
big=$(bytes 24) || exit 1
[ -n "$small" ] && [ -n "$big" ] && [ "$big" -gt 0 ] || { echo "FAIL ocmp_size: no nrt_ocmp_in symbol"; exit 1; }
per=$(((big - small) / 20))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL ocmp_size: $per bytes of nrt_ocmp_in per class (limit $limit): per-class compare arms inline again"
  exit 1
fi
echo "ocmp_size: $small -> $big bytes, $per per class (limit $limit)"
