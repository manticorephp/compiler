#!/usr/bin/env bash
# Read-helper scope guard: a dynamic-name read / isset (`$o->$n`, `isset($o->$n)`) and a wide named read of a cell receiver
# in a method go through a shared class-switch helper per scope. A class that can see no non-public property (it declares
# none and is related to no class that does) reads as global code does and shares the global helper; before, every method
# scope of a program with any private property had its own copy of the whole-program switch.
#   [MC=compiler] bash tests/native/read_scope_share_size.sh
# Measured (dynamic read / isset helpers, 6 util scopes + Secret + global): per scope 14, shared 3.
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${READ_SCOPE_LIMIT:-3}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'class Secret { private int $hidden = 1; public int $a = 2; public function peek(mixed $o, string $n): mixed { return $o->$n; } }'
  for i in $(seq 0 9); do echo "class AppGeneratedModel$i { public int \$id = $i; public string \$name = 'm$i'; }"; done
  for s in $(seq 0 5); do
    echo "class AppGeneratedUtil$s {"
    echo "  public static function get(mixed \$o, string \$n): mixed { return \$o->\$n; }"
    echo "  public static function has(mixed \$o, string \$n): bool { return isset(\$o->\$n); }"
    echo "}"
  done
  echo 'function plain(mixed $o, string $n): mixed { return $o->$n; }'
  echo '$all = [new Secret()];'
  for i in $(seq 0 9); do echo "\$all[] = new AppGeneratedModel$i();"; done
  echo 'foreach ($all as $o) {'
  for s in $(seq 0 5); do echo "  echo AppGeneratedUtil$s::has(\$o, 'id') ? AppGeneratedUtil$s::get(\$o, 'id') : '-', AppGeneratedUtil$s::has(\$o, 'hidden') ? 'h' : '.', ' ';"; done
  echo '  echo isset($o->a) ? plain($o, "a") : "", (new Secret())->peek($o, $o instanceof Secret ? "hidden" : "id"), "\n";'
  echo '}'
  echo 'try { AppGeneratedUtil0::get(new Secret(), "hidden"); } catch (Error $e) { echo $e->getMessage(), "\n"; }'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL read_scope_share_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL read_scope_share_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(nm "$tmp/c" | grep -c ' [tT] .*cellp_[RD]')
if [ "$n" -gt "$limit" ]; then
  echo "FAIL read_scope_share_size: $n dynamic read / isset helpers (limit $limit): scopes that see no non-public property keep copies"
  exit 1
fi
echo "read_scope_share_size: $n dynamic read / isset helpers (limit $limit)"
