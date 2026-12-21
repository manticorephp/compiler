#!/usr/bin/env bash
# Trampoline argument guard: a reflection trampoline (`__mc_rtramp_*`) reads each argument `$a[i]` of its pack through
# one `__nrt_x_elem_at` call (lookup, hint conversion, reference unwrap), the missing key raising beside it, not the
# packed fast path, the lookup, the hint test and the REF unwrap inline per argument. Bytes of the trampolines per
# argument, from their symbol sizes.
#   [MC=compiler] bash tests/native/rtramp_arg_size.sh
# Measured (bytes per argument): inline reads 157, elem_at 61.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${RTRAMP_ARG_LIMIT:-100}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
gen() {
  local ps='' as='' vs='' i
  for i in $(seq 0 $(($1 - 1))); do ps="$ps${ps:+, }mixed \$p$i"; as="$as . \$p$i"; vs="$vs${vs:+, }$i"; done
  echo '<?php'
  for c in 0 1 2 3; do echo "class AppGeneratedService$c { public function run($ps): string { return '$c'$as; } }"; done
  echo 'foreach ([0, 1, 2, 3] as $c) {'
  echo '  $cls = "AppGeneratedService$c";'
  echo "  echo (new ReflectionMethod(\$cls, 'run'))->invokeArgs(new \$cls(), [$vs]), \"\\n\";"
  echo '}'
  echo "try { (new ReflectionMethod('AppGeneratedService0', 'run'))->invokeArgs(new AppGeneratedService0(), ['x' => 1]); } catch (Throwable \$e) { echo get_class(\$e), \"\\n\"; }"
}
bytes() {
  gen "$1" > "$tmp/c$1.php"
  php -d xdebug.mode=off "$tmp/c$1.php" > "$tmp/want$1" 2>&1
  "$mc" compile --backend=native --quiet "$tmp/c$1.php" -o "$tmp/c$1" > "$tmp/log$1" 2>&1 || { echo "FAIL rtramp_arg_size: compile $1" >&2; tail -5 "$tmp/log$1" >&2; exit 1; }
  "$tmp/c$1" > "$tmp/got$1" 2>&1
  # (php names the missing parameter; the trampoline raises on the absent key: only the first lines are compared)
  head -4 "$tmp/want$1" > "$tmp/w4"; head -4 "$tmp/got$1" > "$tmp/g4"
  cmp -s "$tmp/w4" "$tmp/g4" || { echo "FAIL rtramp_arg_size: output differs from php ($1 args)" >&2; diff "$tmp/w4" "$tmp/g4" | head -10 >&2; exit 1; }
  nm -n "$tmp/c$1" | php -r '$t = 0; $p = null; while (($l = fgets(STDIN)) !== false) { $f = explode(" ", trim($l)); if (count($f) < 3) continue; $a = hexdec($f[0]); if ($p !== null) { $t += $a - $p; $p = null; } if (preg_match("/^_?php___mc_rtramp_AppGeneratedService\\d__run$/", $f[2])) $p = $a; } echo $t, "\n";'
}
small=$(bytes 2) || exit 1
big=$(bytes 8) || exit 1
[ -n "$small" ] && [ -n "$big" ] && [ "$big" -gt 0 ] || { echo "FAIL rtramp_arg_size: no trampoline symbol"; exit 1; }
per=$(((big - small) / 24))
if [ "$per" -gt "$limit" ]; then
  echo "FAIL rtramp_arg_size: $per bytes per trampoline argument (limit $limit): argument reads inline again"
  exit 1
fi
echo "rtramp_arg_size: $small -> $big bytes, $per per argument (limit $limit)"
