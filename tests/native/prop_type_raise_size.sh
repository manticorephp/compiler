#!/usr/bin/env bash
# The front end's guard of a store into an `array` property (TypeCheck::arrayPropGuard: `is_scalar` / `is_null`, then
# `TypeError('Cannot assign ' . get_debug_type($v) . ' to property …')`) lowers its throw as one shared cold raise
# (LowerExceptions::raiseParts, php's value name: "true", where get_debug_type says "bool"), not an inline
# get_debug_type + string build per branch. Covers a plain store and a ReflectionProperty::setValue (`__mc_pset_`).
# Measured: f 4540 -> 3728 bytes, __mc_pset_A__a 2104 -> 1584; get_debug_type calls in them 4 + 4 -> 0.
#   [MC=compiler] bash tests/native/prop_type_raise_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
cat > "$tmp/c.php" <<'EOF'
<?php
class A { public array $a = []; }
function f(mixed $v): void { $o = new A(); try { $o->a = $v; echo "ok\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; } }
foreach ([true, false, null, 1, 2.5, "s", new A(), [1]] as $v) {
  f($v);
  try { (new ReflectionProperty(A::class, 'a'))->setValue(new A(), $v); echo "rok\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
EOF
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
# (ReflectionProperty reaches the reflection prelude, whose stdlib demand needs a second round: like `// @nbe-rounds`)
NBE_ROUNDS=2 "$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL prop_type_raise_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL prop_type_raise_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(objdump -d --no-show-raw-insn "$tmp/c" | awk '/^[0-9a-f]+ </ { fn = $2; next } $2 == "bl" && $NF ~ /get_debug_type/ && fn ~ /__mc_pset_A__a>|_php_f>/ { n++ } END { print n + 0 }')
if [ "$n" -gt 0 ]; then
  echo "FAIL prop_type_raise_size: $n get_debug_type calls in the guarded stores (limit 0): the TypeError is built inline again"
  exit 1
fi
echo "prop_type_raise_size: $n get_debug_type calls in the guarded stores (limit 0)"
