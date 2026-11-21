<?php
// call_user_func_array with a runtime-built array: a positional entry after a named one is php's own Error; a
// literal's elements are evaluated before it is refused.
function f($a, $b = 2) { return "$a-$b"; }
class K { public function m($a, $b = 2) { return "m:$a-$b"; } public static function s($a, $b = 3) { return "s:$a-$b"; } }
function mark(string $s): string { echo "eval $s\n"; return $s; }
function build(int $n): array { $r = ['b' => 1]; for ($i = 0; $i < $n; $i++) { $r[] = $i; } return $r; }
foreach (['f', [new K, 'm'], 'K::s'] as $cb) {
    try { echo call_user_func_array($cb, build(1)), "\n"; } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
    echo call_user_func_array($cb, build(0) + ['a' => 9]), "\n";
}
try { echo f(...build(1)), "\n"; } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
try { echo call_user_func_array('f', ['b' => mark('x'), mark('y')]), "\n"; } catch (\Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
