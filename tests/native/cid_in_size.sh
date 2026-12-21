#!/usr/bin/env bash
# Class-set test guard: `instanceof` of a cell, a cell into a typed object parameter and a catch test the class id
# against a set of classes; past two ids that is one `__nrt_cid_in` over the set's sorted table, not a compare chain of
# movz + 3 movk + cmp + b.eq (24 bytes) per class. Bytes of the three sites per class of the program.
#   [MC=compiler] bash tests/native/cid_in_size.sh
# Measured (bytes per class of the program): compare chains 73, tables 0.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${CID_IN_LIMIT:-4}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  echo '<?php'
  echo 'class Base extends Exception {}'
  for i in $(seq 0 $(($1 - 1))); do echo "class AppGeneratedError$i extends Base {}"; done
  echo 'function isb(mixed $o): int { return $o instanceof Base ? 1 : 0; }'
  echo 'function nm(Base $b): string { return get_class($b); }'
  echo 'function via(mixed $o): string { return nm($o); }'
  echo 'function thr(mixed $o): string { try { throw $o; } catch (Base $e) { return "base"; } catch (Exception $e) { return "other"; } }'
  echo '$all = [new Exception("x"), new Base("b"), 7];'
  for i in $(seq 0 $(($1 - 1))); do echo "\$all[] = new AppGeneratedError$i(\"e\");"; done
  echo 'foreach ($all as $o) { echo isb($o); }'
  echo 'echo "\n";'
  echo 'foreach ($all as $o) { try { echo via($o), "\n"; } catch (TypeError $e) { echo "TypeError\n"; } }'
  echo 'foreach ($all as $o) { if ($o instanceof Exception) { echo thr($o), "\n"; } }'
}
bytes() {
  gen "$1" > "$tmp/c$1.php"
  php -d xdebug.mode=off "$tmp/c$1.php" > "$tmp/want$1" 2>&1
  "$mc" compile --backend=native --quiet "$tmp/c$1.php" -o "$tmp/c$1" > "$tmp/log$1" 2>&1 || { echo "FAIL cid_in_size: compile $1" >&2; tail -5 "$tmp/log$1" >&2; exit 1; }
  "$tmp/c$1" > "$tmp/got$1" 2>&1
  cmp -s "$tmp/want$1" "$tmp/got$1" || { echo "FAIL cid_in_size: output differs from php ($1 classes)" >&2; diff "$tmp/want$1" "$tmp/got$1" | head -10 >&2; exit 1; }
  nm -n "$tmp/c$1" | php -r '$t = 0; $p = null; while (($l = fgets(STDIN)) !== false) { $f = explode(" ", trim($l)); if (count($f) < 3) continue; $a = hexdec($f[0]); if ($p !== null) { $t += $a - $p; $p = null; } if (preg_match("/^_?php_(isb|nm|via|thr)$/", $f[2])) $p = $a; } echo $t, "\n";'
}
small=$(bytes 10) || exit 1
big=$(bytes 50) || exit 1
[ -n "$small" ] && [ -n "$big" ] && [ "$big" -gt 0 ] || { echo "FAIL cid_in_size: no site symbol"; exit 1; }
per=$(((big - small) / 40))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL cid_in_size: $per bytes per class at class-set tests (limit $limit): compare chains again"
  exit 1
fi
echo "cid_in_size: $small -> $big bytes, $per per class (limit $limit)"
