#!/usr/bin/env bash
# Dynamic-property size guard: a `$o->$name = $v;` (and `unset($o->$name);`) inside a `switch` arm is a call of the shared
# helper like one in a block (so is a null store, `foreach ($ps as $p) $o->$p = null;`), not an arm per (class, property) of the program inlined into the function.
#   [MC=compiler] bash tests/native/dyn_switch_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${DYN_SWITCH_LIMIT:-70}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in 0 1 2 3 4 5 6 7 8 9 10 11; do
    echo "class D$i { public int \$id$i = 0; public string \$name = ''; public ?array \$opts = null; public \$mixed = null; public ?D0 \$next = null; }"
  done
  cat <<'PHP'
function fill(D1 $o, string $k, string $a, mixed $x): void
{
    switch ($k) {
        case 'a':
            $o->$a = $x;
            break;
        case 'b':
            unset($o->$a);
            break;
        default:
            $o->$a = $x;
    }
}
function wipe(D1 $o, array $ps): void
{
    foreach ($ps as $p) {
        $o->$p = null;
    }
}
$o = new D1;
fill($o, 'a', 'name', 'n');
fill($o, 'z', 'mixed', [3]);
var_dump($o->name, $o->mixed);
fill($o, 'b', 'mixed', 0);
echo isset($o->mixed) ? "set\n" : "unset\n";
$o->opts = [1];
wipe($o, ['opts', 'next']);
var_dump($o->opts, $o->next);
PHP
} > "$tmp/d.php"
php -d xdebug.mode=off "$tmp/d.php" > "$tmp/want" 2>&1
NBE_PAR_MIN=0 NBE_WORKER_TRACE=1 "$mc" compile --backend=native -j 2 --quiet "$tmp/d.php" -o "$tmp/d" 2> "$tmp/trace" || { echo "FAIL dyn_switch_size: compile"; tail -5 "$tmp/trace"; exit 1; }
"$tmp/d" > "$tmp/got" 2>&1
diff -q "$tmp/got" "$tmp/want" > /dev/null || { echo "FAIL dyn_switch_size: output differs from php"; diff "$tmp/got" "$tmp/want" | head -5; exit 1; }
blocks=$(/usr/bin/grep -v '__ndyn' "$tmp/trace" | sed -En 's/^worker lowered (fill|wipe)[^:]*: ([0-9]+) blocks.*/\2/p' | /usr/bin/awk '{t += $1} END {print t + 0}')
[ -n "$blocks" ] || { echo "FAIL dyn_switch_size: no 'worker lowered fill' line (the worker path did not run)"; exit 1; }
if [ "$blocks" -gt "$limit" ]; then
  echo "FAIL dyn_switch_size: fill lowers to $blocks blocks (limit $limit): a dynamic-name store in a switch arm is inlined"
  exit 1
fi
echo "dyn_switch_size: fill = $blocks blocks (limit $limit)"
