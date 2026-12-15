#!/usr/bin/env bash
# Size guard for the exceptional exit of a user function with by-value object / array / mixed parameters: the frame's
# arguments go into the Throwable's `traceArgs` (#841) through one shared helper call each (ObjectRuntime::HOLD,
# LowerExceptions::holdFrameArgs), not the class test + retain + box + append inline. The output stays php's.
#   [MC=compiler] bash tests/native/hold_args_size.sh
# Measured (instructions of h / inline appends in h): before 497 / 3, after 458 / 0.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${HOLD_ARGS_LIMIT:-470}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
cat > "$tmp/c.php" <<'PHP'
<?php
class Box { public function __construct(public int $v) {} }
function f(int $x): int { if ($x > 1) { throw new RuntimeException("x" . $x); } return $x; }
function h(Box $o, array $a, mixed $m): int { if ($m === -1) { return h($o, $a, 0); } return f($o->v + count($a)) + (is_int($m) ? $m : 0); }
echo h(new Box(0), [1], 5), "\n";
try { h(new Box(2), [1, 2], "s"); } catch (RuntimeException $e) { echo $e->getMessage(), " ", count($e->getTrace()), "\n"; }
$keep = null;
try { h(new Box(7), [3], new Box(4)); } catch (RuntimeException $e) { $keep = $e; }
echo $keep->getMessage(), " ", $keep->getTrace()[1]["function"], "\n";
PHP
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL hold_args_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL hold_args_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/<_php_h(\$[^>]*)?>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/h.s"
n=$(/usr/bin/grep -c . "$tmp/h.s" | tr -d ' ')
app=$(/usr/bin/grep -c "nrt_a_append" "$tmp/h.s" | tr -d ' ')
hold=$(/usr/bin/grep -c "nrt_hold_" "$tmp/h.s" | tr -d ' ')
[ "$app" -eq 0 ] || { echo "FAIL hold_args_size: h appends $app argument(s) inline (one ObjectRuntime::HOLD call each)"; exit 1; }
[ "$hold" -ge 3 ] || { echo "FAIL hold_args_size: h calls the hold helper $hold time(s) for 3 held parameters"; exit 1; }
[ "$n" -le "$limit" ] || { echo "FAIL hold_args_size: h is $n instructions (limit $limit)"; exit 1; }
echo "hold_args_size: h $n instructions, $hold hold calls (limit $limit)"
