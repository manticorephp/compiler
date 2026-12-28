#!/usr/bin/env bash
# bcrypt's cost loop (__mc_bcrypt_raw): the table pointers keep their registers though cold arms laid out at the function's end jump back
# into the body (Loops: those are no loops, their weight must not drown the real one), and a table read is one `ldr [base, idx, lsl #3]`
# with its index from a `ubfx` (Fuse). arm64 only.
#   [MC=compiler] bash tests/native/loop_addr_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
case "$(uname -m)" in arm64|aarch64) ;; *) echo "loop_addr_size: skipped (not arm64)"; exit 0 ;; esac
tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
echo '<?php var_dump(password_verify("kitten", "\$2y\$04\$BCryptRequires22ChrctepyX4MZl.tJAwm3yoDlDPTVl9SWUOJ5G"));' > "$tmp/c.php"
"$mc" compile --backend=native --quiet --no-analyze "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL loop_addr_size: compile"; tail -5 "$tmp/log"; exit 1; }
[ "$("$tmp/c")" = "bool(true)" ] || { echo "FAIL loop_addr_size: output"; "$tmp/c"; exit 1; }
# the round loop: from the first extract of the S-box index to the bound of `$r < 17`
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" | awk '/__mc_bcrypt_raw>:/{p=1;next} p&&/^$/{exit} p' > "$tmp/f.s"
awk '/asr.*#(24|0x18)$/{on=1} on{print} on&&/cmp.*#(17|0x11)$/{exit}' "$tmp/f.s" > "$tmp/loop.s"
n=$(/usr/bin/grep -c . "$tmp/loop.s")
[ "$n" -gt 20 ] && [ "$n" -lt 60 ] || { echo "FAIL loop_addr_size: round loop of $n instructions"; exit 1; }
/usr/bin/grep -q '\[sp' "$tmp/loop.s" && { echo "FAIL loop_addr_size: a spill in the round loop"; cat "$tmp/loop.s"; exit 1; }
[ "$(/usr/bin/grep -c 'ldr.*lsl #3\]' "$tmp/loop.s")" = 10 ] && [ "$(/usr/bin/grep -c ubfx "$tmp/loop.s")" = 4 ] || { echo "FAIL loop_addr_size: addressing"; cat "$tmp/loop.s"; exit 1; }
echo "loop_addr_size: ok"
