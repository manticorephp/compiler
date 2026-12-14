#!/usr/bin/env bash
# Out-of-line raise guard: a dynamic-name store through an untyped receiver (Laravel `$clone->{$property} = null`)
# switches over every class and property; each arm's null-receiver Error and property TypeError must cost a few
# instructions (the message's parts and a branch to one shared raise per line), not a Throwable's construction,
# line / file stamps and trace capture per arm. Measures the bytes per class of the two switch helpers (the store's
# `__closure_ndyn_*`, the read's `__cellp_R_*`; N classes, 3 typed properties each).
#   [MC=compiler] bash tests/native/raise_out_size.sh
# Measured (bytes per class): inline raises 2021, shared raise block + out-of-line builder 1380.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${RAISE_OUT_LIMIT:-1600}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  for i in $(seq 0 $(($1 - 1))); do echo "class C$i { public int \$a$i = $i; public string \$s$i = ''; public ?C0 \$o$i = null; }"; done
  echo '$all = [];'
  for i in $(seq 0 $(($1 - 1))); do echo "\$all[] = new C$i;"; done
  cat <<'PHP'
$set = function ($o, $p, $v) {
    $o->{$p} = $v;
};
function run($set, $o, $p, $v) {
    try {
        $set($o, $p, $v);
        echo "ok ", var_export($o->$p, true), "\n";
    } catch (Throwable $e) {
        echo get_class($e), ': ', $e->getMessage(), ' @', $e->getLine(), "\n";
    }
}
run($set, $all[0], 'a0', 5);
run($set, $all[0], 'a0', 'x');
run($set, $all[1], 's1', []);
run($set, $all[1], 'o1', 3);
run($set, null, 'a1', 1);
run($set, $all[1], 'o1', $all[0]);
PHP
}
build() {
  gen "$1" > "$tmp/r$1.php"
  "$mc" compile --backend=native --quiet "$tmp/r$1.php" -o "$tmp/r$1" > "$tmp/log$1" 2>&1 || { echo "FAIL raise_out_size: compile $1"; tail -5 "$tmp/log$1"; exit 1; }
  "$tmp/r$1" > "$tmp/got$1" 2>&1
}
# bytes of the switch helpers: a symbol's size is the distance to the next symbol
text() {
  nm -n "$tmp/r$1" | awk 'function hex(s,  i, v) { v = 0; for (i = 1; i <= length(s); i++) v = v * 16 + index("0123456789abcdef", substr(s, i, 1)) - 1; return v }
    { a = hex($1); if (p ~ /(ndyn|cellp_R)_/) t += a - pa; p = $3; pa = a } END { print t + 0 }'
}
build 20
build 100
small=$(text 20)
big=$(text 100)
php -d xdebug.mode=off "$tmp/r100.php" > "$tmp/want" 2>&1
diff "$tmp/want" "$tmp/got100" > /dev/null || { echo "FAIL raise_out_size: output differs from php"; diff "$tmp/want" "$tmp/got100" | head -10; exit 1; }
per=$(((big - small) / 80))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL raise_out_size: $per bytes per class in the switch helpers (limit $limit): raises are built inline per arm again"
  exit 1
fi
echo "raise_out_size: $small -> $big bytes, $per per class (limit $limit)"
