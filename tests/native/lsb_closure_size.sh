#!/usr/bin/env bash
# LSB closure guard: a late-static-binding method is lowered again per descendant; a closure in it that reads nothing
# of `static` and captures at most `$this` must be ONE function, not one per copy (Laravel's Builder / Model methods).
# A closure that does read `static` is still one per copy. Counts the `__closure_N` symbols of N subclasses.
#   [MC=compiler] bash tests/native/lsb_closure_size.sh
# Measured (closure functions for 30 subclasses): one per copy 62, shared 2 (the `static` arrow fn is fused into its array_map).
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${LSB_CLOSURE_LIMIT:-40}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  cat <<'PHP'
class Base {
    public array $items = [3, 1, 2];
    public static function make(): static { return new static(); }
    public function sorted(): array {
        $x = static::class;
        $a = $this->items;
        usort($a, function ($l, $r) { return $l <=> $r; });
        $twice = array_map(fn($v) => $v * 2, $a);
        $named = array_map(function ($v) { return get_class($this) . ':' . $v; }, $twice);
        $late = array_map(fn($v) => static::class . '=' . $v, $a);
        return [$x, $named, $late];
    }
}
PHP
  for i in $(seq 0 29); do echo "class S$i extends Base {}"; done
  echo 'echo json_encode(Base::make()->sorted()), "\n";'
  for i in $(seq 0 29); do echo "echo json_encode(S$i::make()->sorted()), \"\\n\";"; done
} > "$tmp/l.php"
php -d xdebug.mode=off "$tmp/l.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/l.php" -o "$tmp/l" > "$tmp/log" 2>&1 || { echo "FAIL lsb_closure_size: compile"; tail -5 "$tmp/log"; exit 1; }
"$tmp/l" > "$tmp/got" 2>&1
diff "$tmp/want" "$tmp/got" > /dev/null || { echo "FAIL lsb_closure_size: output differs from php"; diff "$tmp/want" "$tmp/got" | head -10; exit 1; }
n=$(nm "$tmp/l" | LC_ALL=C /usr/bin/grep -cE ' _php___closure_[0-9]+$')
if [ "$n" -gt "$limit" ]; then
  echo "FAIL lsb_closure_size: $n closure functions (limit $limit): LSB copies clone closures that do not read static"
  exit 1
fi
echo "lsb_closure_size: $n closure functions (limit $limit)"
