#!/usr/bin/env bash
# Size guard for a data word loaded or stored through its symbol (the shadow stack's depth word, a static, a class
# table slot): `adrp` + `ldr/str [x, sym@PAGEOFF]`, not `adrp` + `add` + `ldr/str [x, #off]` (Arm64 Isel::foldAdr,
# Reloc::PAGEOFF12_LD64). arm64 only.
#   [MC=compiler] bash tests/native/adr_fold_size.sh
# Measured (adrp+add+ldr/str triples in the whole binary / instructions of g): before 19 / 346, after 11 / 343 (an address used
# twice, the depth word loaded and stored back, keeps its add: two page-offset accesses would cost as much). bench http_parse
# __text 294248 -> 293888.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${ADR_FOLD_LIMIT:-345}
case "$(uname -m)" in arm64|aarch64) ;; *) echo "adr_fold_size: skipped (not arm64)"; exit 0 ;; esac
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
cat > "$tmp/c.php" <<'PHP'
<?php
class C { public static int $n = 0; public static array $log = []; }
function f(int $x): int { if ($x > 3) { throw new RuntimeException("f$x"); } C::$n += $x; return C::$n; }
function g(int $x): int { if ($x < 0) { return g(-$x); } $s = 0; for ($i = 0; $i < $x; $i++) { try { $s += f($i); } catch (RuntimeException $e) { C::$log[] = $e->getMessage(); } } return $s + C::$n; }
echo g(6), "\n", implode(",", C::$log), "\n", C::$n, "\n";
PHP
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL adr_fold_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL adr_fold_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
objdump -d --no-show-raw-insn --no-leading-addr "$tmp/c" > "$tmp/all.s"
# adrp xA; add xA, xA, #lo; ldr/str xT, [xA, #k] with k a multiple of 8: the page offset could ride in the load
tri=$(awk '{ if (p2 ~ /^[ \t]*adrp\t/ && p1 ~ /^[ \t]*add\t/ && $0 ~ /^[ \t]*(ldr|str)\tx[0-9]+, \[x[0-9]+(, #(0x)?[0-9a-f]+)?\]$/) { split(p2, a, /[ \t,]+/); split(p1, b, /[ \t,]+/); split($0, c, /[ \t,\[]+/); if (a[3] == b[3] && b[3] == b[4] && c[4] == b[3]) n++ } p2 = p1; p1 = $0 } END { print n + 0 }' "$tmp/all.s")
awk '/<_php_g>:/{p=1;next} p&&/^$/{exit} p' "$tmp/all.s" > "$tmp/g.s"
n=$(/usr/bin/grep -c . "$tmp/g.s" | tr -d ' ')
[ "$tri" -le "${ADR_FOLD_TRI:-11}" ] || { echo "FAIL adr_fold_size: $tri adrp+add+ldr/str triples (the page offset belongs in the load/store)"; exit 1; }
[ "$n" -le "$limit" ] || { echo "FAIL adr_fold_size: g is $n instructions (limit $limit)"; exit 1; }
echo "adr_fold_size: g $n instructions, $tri adrp+add+ldr/str triples (limit $limit)"
