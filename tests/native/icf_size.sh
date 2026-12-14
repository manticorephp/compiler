#!/usr/bin/env bash
# Identical code folding guard: functions whose machine code and relocations are identical are one body, every name a
# symbol at its address (Text::put). 40 functions with one body must take a handful of addresses, not 40; the output
# and a php trace through the folded copies (names and lines come from the shadow stack) stay php's.
#   [MC=compiler] bash tests/native/icf_size.sh
# Measured (distinct addresses of the 40 f<N> symbols): unfolded 40, folded 1.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${ICF_LIMIT:-4}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  for i in $(seq 1 40); do
    echo "function f$i(array \$a): string { \$s = ''; foreach (\$a as \$k => \$v) { \$s .= \$k . '=' . strtoupper(\$v) . ';'; } return \$s; }"
  done
  for i in $(seq 1 40); do echo "echo f$i(['a' => 'x', 'b' => 'y$i']), \"\\n\";"; done
} > "$tmp/f.php"
{
  echo '<?php'
  for i in 1 2 3; do echo "function g$i(int \$n): string { if (\$n > 0) { \$t = ''; foreach ((new Exception('e'))->getTrace() as \$f) { \$t .= \$f['function'] . ':' . \$f['line'] . ' '; } return \$t; } return ''; }"; done
  echo 'echo g1(1), "\n", g2(1), "\n", g3(1), "\n";'
} > "$tmp/t.php"
for p in f t; do
  php -d xdebug.mode=off "$tmp/$p.php" > "$tmp/$p.want" 2>&1
  "$mc" compile --backend=native --quiet "$tmp/$p.php" -o "$tmp/$p" > "$tmp/$p.log" 2>&1 || { echo "FAIL icf_size: compile $p"; tail -5 "$tmp/$p.log"; exit 1; }
  "$tmp/$p" 2>&1 | sed "s|$tmp/||g" > "$tmp/$p.got"
  sed "s|$tmp/||g" "$tmp/$p.want" > "$tmp/$p.want2"
  diff "$tmp/$p.want2" "$tmp/$p.got" > /dev/null || { echo "FAIL icf_size: $p output differs from php"; diff "$tmp/$p.want2" "$tmp/$p.got" | head -10; exit 1; }
done
n=$(nm "$tmp/f" | LC_ALL=C /usr/bin/grep -E ' _?php_f[0-9]+(\$|$)' | awk '{print $1}' | sort -u | wc -l | tr -d ' ')
all=$(nm "$tmp/f" | LC_ALL=C /usr/bin/grep -cE ' _?php_f[0-9]+(\$|$)')
[ "$all" -ge 40 ] || { echo "FAIL icf_size: $all f<N> symbols (want 40: a folded copy keeps its name)"; exit 1; }
if [ "$n" -gt "$limit" ]; then
  echo "FAIL icf_size: 40 identical functions at $n addresses (limit $limit): identical bodies are not folded"
  exit 1
fi
echo "icf_size: 40 identical functions at $n addresses (limit $limit)"
