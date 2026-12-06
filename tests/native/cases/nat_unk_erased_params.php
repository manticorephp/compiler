<?php
// Parameters the front end leaves `unknown` (bare `array`, untyped) are cells natively: what flows from them
// (a return, a ternary join, a call node) is typed by one more inference run, so it agrees with the callee.
function id(array $v) { return $v; }
$value = ['a' => 'x', 'b' => true];
foreach (['id'] as $c) { $value = $c($value); }
echo json_encode($value), "\n";

class C { public function f(array $a) { array_walk_recursive($a, static function (&$item) { $item = 'S'; }); return $a; } }
$d = ['a' => 'x', 'c' => ['e' => 'f']];
$r = (new C)->f($d);
echo json_encode($d), ' ', json_encode($r), "\n";

function open(array $options): string { return isset($options[2]) ? (string) $options[2] : '-'; }
function call_open(?array $options = null): void { echo open($options === null ? [] : $options), "\n"; }
call_open([2 => 3]);
call_open();

function pick($x, $y) { return $x ?: $y; }
var_dump(pick(0, 'b'), pick([1], 2));

function wrap($v) { return [$v]; }
$w = 'wrap';
var_dump($w(1.5));

$e = [];
var_dump(array_pop($e), array_shift($e));
