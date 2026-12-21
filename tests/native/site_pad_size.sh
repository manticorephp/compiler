#!/usr/bin/env bash
# Site-pad size guard: a user call into an internal (prelude / stdlib) body gets a cold edge that hands the pending
# Throwable to __nrt_exc_site with the call's line and file (php reports a Throwable built inside at the user call site).
# The class test (a Throwable, not an exit / destroy marker) and the line / file slot offsets live in the helper, so the
# edge is takeexc + one call + setexc. 50 such calls in g(); the output and the reported line stay php's.
#   [MC=compiler] bash tests/native/site_pad_size.sh
# Measured (instructions of g): 6854 with the class test in every pad (and before the literal addend fold), 5852 now.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${SITE_PAD_LIMIT:-6200}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'function g(string $s): int { $n = 0;'
  for i in $(seq 1 50); do echo "\$n += count(json_decode('[' . \$s . ',$i]', true, 512, JSON_THROW_ON_ERROR));"; done
  echo 'return $n; }'
  echo 'echo g("1"), "\n";'
  echo 'try { g("{bad"); } catch (JsonException $e) { echo get_class($e), " ", $e->getLine(), " ", basename($e->getFile()), "\n"; }'
  echo 'try { echo intdiv(1, 0); } catch (DivisionByZeroError $e) { echo $e->getLine(), "\n"; }'
} > "$tmp/s.php"
php -d xdebug.mode=off "$tmp/s.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/s.php" -o "$tmp/s" > "$tmp/log" 2>&1 || { echo "FAIL site_pad_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/s" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL site_pad_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
n=$(objdump -d --no-show-raw-insn --no-leading-addr "$tmp/s" | awk '/<_php_g>:/{p=1;next} p&&/^$/{exit} p{n++} END{print n+0}')
[ "$n" -le "$limit" ] || { echo "FAIL site_pad_size: g is $n instructions for 50 internal calls (limit $limit): the class test is back in each pad"; exit 1; }
echo "site_pad_size: g $n instructions for 50 internal calls (limit $limit)"
