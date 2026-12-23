#!/usr/bin/env bash
# A program that builds traces (the shadow stack is on) pays nothing hot for an inlined `Runtime\Unsafe` op: its range check
# (`if (__unsafe_checked())`) is constant false, so the arm with the named call is not lowered (Lower::backendTruth) and the
# op keeps no depth-word protocol (LowerExceptions::traceExit). Counts the stores of g(), 8 byte loads in a loop.
#   [MC=compiler] bash tests/native/trace_unsafe_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${TRACE_UNSAFE_LIMIT:-24}
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
{
  echo '<?php function g(string $s, int $n): int { $p = \Runtime\Unsafe\addr($s); $t = 0; for ($i = 0; $i < $n; $i += 8) {'
  for i in 0 1 2 3 4 5 6 7; do echo "\$t ^= \\Runtime\\Unsafe\\load_u8(\$p, \$i + $i);"; done
  echo '} return $t; } echo g(str_repeat("abcdefgh", 40), 312), "\n"; echo strlen((new Exception("e"))->getTraceAsString()), "\n";'
} > "$tmp/c.php"
"$mc" compile --backend=native --quiet --no-analyze "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL trace_unsafe_size: compile"; tail -5 "$tmp/log"; exit 1; }
[ "$("$tmp/c" | tr '\n' ' ')" = "8 9 " ] || { echo "FAIL trace_unsafe_size: output"; "$tmp/c"; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/<_php_g>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/g.s"
[ -s "$tmp/g.s" ] || { echo "FAIL trace_unsafe_size: no g in the binary"; exit 1; }
n=$(awk '{ split($0, f, /[ \t,]+/); if (f[2] == "str" && $0 !~ /\[sp/) c++ } END { print c + 0 }' "$tmp/g.s")
[ "$n" -le "$limit" ] || { echo "FAIL trace_unsafe_size: $n stores in g for 8 byte loads (limit $limit)"; exit 1; }
echo "trace_unsafe_size: $n stores in g for 8 byte loads (limit $limit)"
