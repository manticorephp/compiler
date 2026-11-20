<?php
// call_user_func_array() with a literal array: string keys are named arguments, integer keys positional
class Magic { public function __call(string $name, array $args): string { return $name . json_encode($args); } }
function f(int $a = 1, int $b = 2, int ...$rest): string { return "$a,$b," . json_encode($rest); }
$o = new Magic();
echo call_user_func_array([$o, 'named'], ['a' => 1, 'b' => 2]), "\n";
echo call_user_func_array([$o, 'mixed'], [7, 'k' => 8]), "\n";
echo call_user_func_array('f', ['b' => 5]), "\n";
echo call_user_func_array('f', [3, 'b' => 4]), "\n";
echo call_user_func_array('f', [5 => 9, 6 => 8, '7' => 6]), "\n";
