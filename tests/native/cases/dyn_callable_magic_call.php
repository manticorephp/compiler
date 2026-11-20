<?php
// A callable naming a method the class does not declare reaches its __call (spread, call_user_func, named arguments, is_callable)
class Magic {
    public function real(int $x): int { return $x * 10; }
    public function __call(string $name, array $args): string { return $name . '(' . json_encode($args) . ')'; }
}
class Plain { public function real(int $x): int { return $x; } }
function via(object $o, string $m, array $args): mixed { return $o->{$m}(...$args); }
$o = new Magic();
echo via($o, 'real', [4]), "\n";
echo via($o, 'ghost', [1, 'b']), "\n";
echo call_user_func([$o, 'other'], 7), "\n";
echo call_user_func_array([$o, 'named'], ['a' => 1, 'b' => 2]), "\n";
$cb = [$o, 'viaVar'];
echo $cb(3, 4), "\n";
var_dump(is_callable([$o, 'anything']), is_callable([new Plain(), 'anything']));
try { via(new Plain(), 'ghost', []); } catch (Error $e) { echo $e->getMessage(), "\n"; }
