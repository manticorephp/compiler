#!/usr/bin/env bash
# Constant array literal guard: a function returning constant literals answers static data — its code calls no array
# allocator / insert helper (every literal used to be rebuilt, hash index and all, on every evaluation).
#   [MC=compiler] bash tests/native/const_array_size.sh
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
cat > "$tmp/a.php" <<'PHP'
<?php
function lits(int $i): array {
    if ($i === 0) { return ['a' => 1, 'b' => 2]; }
    if ($i === 1) { return [5 => 'x', 2 => 'y']; }
    if ($i === 2) { return [[1.5, 2.5], [], [3.5]]; }
    if ($i === 3) { return [1, null, true]; }
    return ['p', 'q'];
}
for ($i = 0; $i < 5; $i++) { echo json_encode(lits($i)), "\n"; }
PHP
"$mc" compile --backend=native --quiet "$tmp/a.php" -o "$tmp/a" > /dev/null 2>&1 || { echo "FAIL const_array_size: compile"; exit 1; }
# the disassembled body of lits (llvm and GNU objdump both head it `<symbol>:`)
body=$(objdump -d "$tmp/a" | LC_ALL=C awk '/<_?php_lits>:$/ {on = 1; print; next} on && />:$/ {exit} on {print}')
[ -n "$body" ] || { echo "FAIL const_array_size: no lits function in the binary"; exit 1; }
if echo "$body" | LC_ALL=C grep -Eq '__nrt_a_(alloc|set|append)'; then
  echo "FAIL const_array_size: a constant literal is built at run time"; exit 1
fi
echo "const_array_size: ok"
