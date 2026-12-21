#!/usr/bin/env bash
# Size guard for spill slots: vregs whose intervals do not overlap share one (RangeScan::shareSlots), so a function
# spilling the same number of values in each of several phases has a frame of one phase's spills, not all of them.
# A big frame also costs code: a slot past `ldr [sp, #32760]` takes mov + add + ldr per access.
#   [MC=compiler] bash tests/native/spill_share_size.sh
# Measured (g's frame bytes / instructions): before 464 / 1125, after 208 / 1125.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${SPILL_FRAME_LIMIT:-240}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'function h(int $x): int { if ($x < -100) { throw new RuntimeException("h"); } return $x + 1; }'
  printf 'function g(int $x): int { if ($x < 0) { return g(-$x); } $t = 0;'
  for p in 1 2 3; do
    for i in $(seq 1 24); do printf ' $a%d_%d = h($x + %d);' "$p" "$i" "$((p * 100 + i))"; done
    printf ' $t += 0'
    for i in $(seq 1 24); do printf ' + $a%d_%d' "$p" "$i"; done
    printf ';'
  done
  echo ' return $t; }'
  echo 'echo g(3), "\n";'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL spill_share_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL spill_share_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/<_php_g>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/g.s"
n=$(/usr/bin/grep -c . "$tmp/g.s" | tr -d ' ')
# the frame: the prologue's `sub sp, sp, #N` (arm64) / `sub rsp, N` (x86_64)
fr=$(/usr/bin/grep -m1 -E "sub[[:space:]]+(sp, sp, #|rsp, |\\\$)" "$tmp/g.s" | /usr/bin/grep -oE "(0x[0-9a-f]+|[0-9]+)" | tail -1)
fr=$((fr))
[ "$fr" -le "$limit" ] || { echo "FAIL spill_share_size: g's frame is $fr bytes (limit $limit): spills that never overlap should share slots"; exit 1; }
echo "spill_share_size: g frame $fr bytes, $n instructions (limit $limit)"
