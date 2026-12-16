#!/usr/bin/env bash
# `static::class` guard: in an instance method `static` is the object's class, read off `$this` (get_class), so a method
# whose only late-static use it is gets no per-descendant copy (`A__m__lsbB`). Twig's Node::__toString, getNode and
# getAttribute name `static::class` in their messages and had one copy per node class (~18 MB of symfony-demo).
# A static method, a closure and `new static` keep their copies.
#   [MC=compiler] bash tests/native/lsb_static_class_size.sh
# Measured (LSB copies of AppNode, 20 subclasses): static::class copied 100, read off $this 60 (make, twin, viaClosure).
set -u
root=$(cd "$(dirname "$0")/../.." && pwd)
mc=${MC:-$root/bin/manticore}
limit=${LSB_STATIC_CLASS_LIMIT:-60}
tmp=${KEEPDIR:-$(mktemp -d)}
trap '[ -n "${KEEPDIR:-}" ] || rm -rf "$tmp"' EXIT
{
  echo '<?php'
  echo 'class AppNode {'
  echo '  public function describe(): string { return "node " . static::class; }'
  echo '  public function fail(string $n): never { throw new LogicException(sprintf("no %s on %s", $n, static::class)); }'
  echo '  public function twin(): static { return new static(); }'
  echo '  public static function make(): string { return static::class; }'
  echo '  public function viaClosure(): string { $f = function () { return static::class; }; return $f(); }'
  echo '}'
  for i in $(seq 0 19); do echo "class AppGeneratedNode$i extends AppNode {}"; done
  echo '$all = [new AppNode()];'
  for i in $(seq 0 19); do echo "\$all[] = new AppGeneratedNode$i();"; done
  echo 'foreach ($all as $n) {'
  echo '  echo $n->describe(), " ", get_class($n->twin()), " ", $n::make(), " ", $n->viaClosure(), "\n";'
  echo '  try { $n->fail("x"); } catch (LogicException $e) { echo $e->getMessage(), "\n"; }'
  echo '}'
} > "$tmp/c.php"
php -d xdebug.mode=off "$tmp/c.php" > "$tmp/want" 2>&1
"$mc" compile --backend=native --quiet "$tmp/c.php" -o "$tmp/c" > "$tmp/log" 2>&1 || { echo "FAIL lsb_static_class_size: compile" >&2; tail -5 "$tmp/log" >&2; exit 1; }
"$tmp/c" > "$tmp/got" 2>&1
cmp -s "$tmp/want" "$tmp/got" || { echo "FAIL lsb_static_class_size: output differs from php" >&2; diff "$tmp/want" "$tmp/got" | head -10 >&2; exit 1; }
n=$(nm "$tmp/c" | grep -c ' [tT] _\{0,1\}php_AppNode__\(describe\|fail\)__lsb')
m=$(nm "$tmp/c" | grep -c ' [tT] _\{0,1\}php_AppNode__.*__lsb')
if [ "$n" -gt 0 ] || [ "$m" -gt "$limit" ]; then
  echo "FAIL lsb_static_class_size: $n copies of the static::class instance methods, $m LSB copies in all (limit $limit)"
  exit 1
fi
echo "lsb_static_class_size: $m LSB copies (limit $limit), none for static::class instance methods"
