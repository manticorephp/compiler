#!/usr/bin/env bash
# A small callee whose branch is if-converted (IfConvert) is inlined with the branch, not with the `sel`: the caller folds a constant
# condition and reads the value's range off the branch, so its `+ 1` keeps no overflow check. arm64 only.
#   [MC=compiler] bash tests/native/ifconvert_inline_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
case "$(uname -m)" in arm64|aarch64) ;; *) echo "ifconvert_inline_size: skipped (not arm64)"; exit 0 ;; esac
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
cat > "$tmp/c.php" <<'PHP'
<?php
function pk(int $x, bool $le): int { return $le ? $x : $x >> 8; }
function cl(int $x): int { return $x < 0 ? 0 : ($x > 100 ? 100 : $x); }
function u(int $a): int { return pk($a, true); }
function w(int $a): int { return cl($a) + 1; }
echo u($argc + 4), ' ', w($argc + 500), ' ', w(-$argc), ' ', w($argc + 41), ' ', pk($argc + 1023, $argc > 7), "\n";
PHP
"$mc" compile --backend=native --quiet --no-analyze "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL ifconvert_inline_size: compile"; tail -5 "$tmp/log"; exit 1; }
[ "$("$tmp/c")" = "5 101 1 43 4" ] || { echo "FAIL ifconvert_inline_size: output"; "$tmp/c"; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" > "$tmp/all.s"
fn() { awk -v f="<_php_$1>:" '$0 ~ f {p=1;next} p&&/^$/{exit} p' "$tmp/all.s"; }
[ -n "$(fn u)" ] && [ -n "$(fn w)" ] || { echo "FAIL ifconvert_inline_size: no u / w in the binary"; exit 1; }
fn u | /usr/bin/grep -q 'csel\|cbz\|cbnz\|b\.' && { echo "FAIL ifconvert_inline_size: u still picks by a constant"; fn u; exit 1; }
fn w | /usr/bin/grep -q 'adds\|b\.vs\|stp' && { echo "FAIL ifconvert_inline_size: w checks an addition that cannot overflow"; fn w; exit 1; }
fn w | /usr/bin/grep -q csel || { echo "FAIL ifconvert_inline_size: w is not if-converted"; fn w; exit 1; }
echo "ifconvert_inline_size: ok"
