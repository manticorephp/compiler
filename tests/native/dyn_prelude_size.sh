#!/usr/bin/env bash
# Prelude dynamic-property stores (PDO's fetch paths, stdlib.md §85) call the shared `C__ndyn_` helper instead of an
# inline class/name switch per site: PDOStatement::makeObject / buildRow must stay small, and the helpers few.
#   [MC=compiler] bash tests/native/dyn_prelude_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_PRELUDE_LIMIT:-1000}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in 0 1 2 3 4 5 6 7 8 9 10 11; do
    echo "#[AllowDynamicProperties] class R$i { public \$id; public string \$name = ''; public ?array \$opts = null; public ?R0 \$next = null; }"
  done
  echo '$keep = [new R0, new R1, new R2, new R3, new R4, new R5, new R6, new R7, new R8, new R9, new R10, new R11];'
  cat <<'PHP'
$pdo = new PDO('sqlite::memory:');
$pdo->exec('create table t (id integer, name text, extra text)');
$pdo->exec("insert into t values (1, 'a', 'x'), (2, 'b', 'y')");
foreach ($pdo->query('select id, name, extra from t')->fetchAll(PDO::FETCH_CLASS, 'R5') as $r) { echo $r->id, $r->name, $r->extra, "\n"; }
foreach ($pdo->query('select id, name, extra from t')->fetchAll(PDO::FETCH_CLASS | PDO::FETCH_PROPS_LATE, 'R11') as $r) { echo $r->id, $r->name, $r->extra, "\n"; }
$o = $pdo->query('select id, name from t')->fetch(PDO::FETCH_OBJ);
echo $o->id, $o->name, "\n";
PHP
} > "$tmp/p.php"
php -d xdebug.mode=off "$tmp/p.php" > "$tmp/want" 2>&1
NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/p.php" -o "$tmp/p" 2> "$tmp/trace" || { echo "FAIL dyn_prelude_size: compile"; tail -5 "$tmp/trace"; exit 1; }
"$tmp/p" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL dyn_prelude_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
n=$(/usr/bin/grep -c '^worker lowered PDOStatement__ndyn_' "$tmp/trace")
[ "$n" -gt 0 ] || { echo "FAIL dyn_prelude_size: no prelude helper line (the stores stayed inline, or the worker path did not run)"; exit 1; }
[ "$n" -le 3 ] || { echo "FAIL dyn_prelude_size: $n prelude helpers (limit 3): helpers are not shared"; exit 1; }
b=$(/usr/bin/grep -a '^worker lowered PDOStatement__makeObject:' "$tmp/trace" | sed -E 's/.*: ([0-9]+) blocks.*/\1/')
[ -n "$b" ] && [ "$b" -le "$limit" ] || { echo "FAIL dyn_prelude_size: PDOStatement::makeObject is ${b:-?} blocks (limit $limit): its stores are inline"; exit 1; }
echo "dyn_prelude_size: $n helpers, makeObject $b blocks (limit $limit)"
