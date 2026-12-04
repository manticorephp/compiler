#!/usr/bin/env bash
# Shared dynamic-property helper guard (stdlib.md §82): M functions with `$o->$name = $v;` and `unset($o->$name);` of one
# shape and one scope must call ONE store helper and ONE unset helper program-wide, not one of each per function.
# The compile runs the forked lowering workers (NBE_PAR_MIN=0 -j 2) with NBE_WORKER_TRACE=1: every helper is a
# `worker lowered ...__ndyn...: N blocks` line. The methods of one class are a second scope (visibility differs by class): one more pair.
#   [MC=compiler] bash tests/native/dyn_share_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_SHARE_LIMIT:-6}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in 0 1 2 3 4 5 6 7 8 9 10 11; do
    echo "class D$i { public int \$id$i = 0; public string \$name = ''; public ?array \$opts = null; public \$mixed = null; public ?D0 \$next = null; }"
    echo "function s$i(array \$objects, int \$i, string \$a, mixed \$x): void { \$objects[\$i]->\$a = \$x; }"
    echo "function u$i(array \$objects, int \$i, string \$a): void { unset(\$objects[\$i]->\$a); }"
    echo "function e$i(array &\$refs, object \$o, string \$a, int \$k): void { \$o->\$a = &\$refs[\$k]; } function g$i(array &\$refs, object \$o, string \$a, string \$k): void { \$o->\$a = &\$refs[\$k]; }"
    echo "function r$i(array &\$props, object \$o): void { foreach (\$props as \$name => &\$value) { \$o->\$name = &\$value; } }"
  done
  echo 'class M {'
  for i in 0 1 2 3 4 5 6 7 8 9 10 11; do
    echo "public function s$i(array \$objects, int \$i, string \$a, mixed \$x): void { \$objects[\$i]->\$a = \$x; } public function u$i(array \$objects, int \$i, string \$a): void { unset(\$objects[\$i]->\$a); }"
  done
  echo '}'
  echo '$o = [new D0, new D1, new D2];'
  for i in 0 1 2 3 4 5 6 7 8 9 10 11; do
    echo "s$i(\$o, 1, 'name', 'a$i'); (new M)->s$i(\$o, 2, 'mixed', [$i]); u$i(\$o, 1, 'opts'); \$pr = ['mixed' => 1]; r$i(\$pr, \$o[0]); (new M)->u$i(\$o, 2, 'next'); \$rf = [1 => 'a', 'x' => 'b']; \$sc = new stdClass; e$i(\$rf, \$sc, 'e$i', 1); g$i(\$rf, \$sc, 'g$i', 'x'); \$rf[1] = 'A';"
  done
  cat <<'PHP'
var_dump($o[1]->name, $o[2]->mixed, isset($o[1]->opts), isset($o[2]->next));
try {
    s11($o, 0, 'id0', 'x');
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
PHP
} > "$tmp/d.php"
php -d xdebug.mode=off "$tmp/d.php" > "$tmp/want" 2>&1
NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d.php" -o "$tmp/d" 2> "$tmp/trace" || { echo "FAIL dyn_share_size: compile"; tail -5 "$tmp/trace"; exit 1; }
"$tmp/d" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL dyn_share_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
n=$(/usr/bin/grep -c '^worker lowered .*__ndyn' "$tmp/trace")
[ "$n" -gt 0 ] || { echo "FAIL dyn_share_size: no helper line (the worker path did not run)"; exit 1; }
if [ "$n" -gt "$limit" ]; then
  echo "FAIL dyn_share_size: $n dynamic-property helpers for 84 same-shape statements (limit $limit): helpers are not shared across functions"
  exit 1
fi
echo "dyn_share_size: $n helpers (limit $limit)"
