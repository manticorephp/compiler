#!/usr/bin/env bash
# Spill traffic through the scratch register (Arm64\Isel): a spilled zero is stored as `str xzr` (not `mov x16, xzr` +
# `str x16`), a spilled value moved into an allocated register loads straight into it (not `ldr x16` + `mov xN, x16`), and a
# run of spilled copies of one constant materializes it once. Measured on this program: 1411 zero spills and 1535
# load-then-move pairs before; 0 and 1 after.
#   [MC=compiler] bash tests/native/spill_move_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${SPILL_MOVE_LIMIT:-8}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
cat > "$tmp/c.php" <<'EOF'
<?php
class A { public int $i = 1; public ?string $s = null; public array $a = []; private float $f = 1.5; public $m = 0; }
$o = new A();
foreach (['i', 's', 'a', 'f', 'm'] as $p) { $rp = new ReflectionProperty(A::class, $p); $rp->setValue($o, $p === 'a' ? [1] : 7); var_dump($rp->getValue($o)); }
try { (new ReflectionProperty(A::class, 'i'))->setValue($o, 'x'); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
EOF
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
# (ReflectionProperty reaches the reflection prelude, whose stdlib demand needs a second round: like `// @nbe-rounds`)
NBE_ROUNDS=2 "$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL spill_move_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL spill_move_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(objdump -d --no-show-raw-insn "$tmp/c" | awk '$1 ~ /:$/ && NF >= 2 { op = $2; a = $3; b = $4; sub(/,$/, "", a); sub(/,$/, "", b)
  if (pop == "mov" && pa == "x16" && pb == "xzr" && op == "str" && a == "x16") z++
  if (pop == "ldr" && pa == "x16" && op == "mov" && b == "x16") l++
  pop = op; pa = a; pb = b } END { print z + 0, l + 0 }')
set -- $n
if [ "$1" -gt 0 ] || [ "$2" -gt "$limit" ]; then
  echo "FAIL spill_move_size: $1 zero spills through x16, $2 load-then-move pairs (limit 0 / $limit)"
  exit 1
fi
echo "spill_move_size: $1 zero spills through x16, $2 load-then-move pairs (limit 0 / $limit)"
