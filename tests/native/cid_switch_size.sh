#!/usr/bin/env bash
# Class-switch compare guard: a cell receiver's class switch tests each arm's class by the descriptor address the object
# carries (adrp + add + cmp + b.eq), not by its 64-bit class id (movz + 3 movk + cmp + b.eq). Bytes of the call site and
# its shared method helpers per class of the program, from their symbol sizes.
#   [MC=compiler] bash tests/native/cid_switch_size.sh
# Measured (bytes per class of the program): 64-bit class ids 84, descriptor addresses 76.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${CID_SWITCH_LIMIT:-80}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  for i in $(seq 0 $(($1 - 1))); do echo "class AppModelGeneratedEntity$i { public function m(int \$x): int { return \$x + $i; } }"; done
  echo 'enum E { case A; public function m(int $x): int { return -$x; } }'
  echo 'function site(mixed $o): mixed { return $o->m(2); }'
  echo '$all = [E::A, function () {}];'
  for i in $(seq 0 $(($1 - 1))); do echo "\$all[] = new AppModelGeneratedEntity$i;"; done
  echo 'foreach ($all as $o) { try { echo site($o), "\n"; } catch (Error $e) { echo get_class($e), "\n"; } }'
  echo 'function gen() { yield 1; } try { site(gen()); } catch (Error $e) { echo get_class($e), "\n"; }'
}
bytes() {
  gen "$1" > "$tmp/c$1.php"
  php -d xdebug.mode=off "$tmp/c$1.php" > "$tmp/want$1" 2>&1
  "$mc" compile --backend=native --quiet "$tmp/c$1.php" -o "$tmp/c$1" > "$tmp/log$1" 2>&1 || { echo "FAIL cid_switch_size: compile $1" >&2; tail -5 "$tmp/log$1" >&2; exit 1; }
  "$tmp/c$1" > "$tmp/got$1" 2>&1
  cmp -s "$tmp/want$1" "$tmp/got$1" || { echo "FAIL cid_switch_size: output differs from php ($1 classes)" >&2; diff "$tmp/want$1" "$tmp/got$1" | head -10 >&2; exit 1; }
  # the call's code: the site and its shared method helpers (each symbol's size = the next address minus its own)
  nm -n "$tmp/c$1" | php -r '$t = 0; $p = null; while (($l = fgets(STDIN)) !== false) { $f = explode(" ", trim($l)); if (count($f) < 3) continue; $a = hexdec($f[0]); if ($p !== null) { $t += $a - $p; $p = null; } if (preg_match("/^_?php_(site|.*__cellmm_.*)$/", $f[2])) $p = $a; } echo $t, "\n";'
}
small=$(bytes 20) || exit 1
big=$(bytes 60) || exit 1
[ -n "$small" ] && [ -n "$big" ] && [ "$big" -gt 0 ] || { echo "FAIL cid_switch_size: no site symbol"; exit 1; }
per=$(((big - small) / 40))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL cid_switch_size: $per bytes per class at a cell call site (limit $limit): class arms compare 64-bit class ids again"
  exit 1
fi
echo "cid_switch_size: $small -> $big bytes, $per per class (limit $limit)"
