<?php
// builtins called by a name built at run time, by call_user_func, by array_map
function pick(int $i): string { return ['str' . 'len', 'str' . 'toupper', 'in' . 'tdiv', 'ma' . 'x', 'mi' . 'n', 'cou' . 'nt', 'str' . '_repeat'][$i]; }
$f = pick(0); var_dump($f('hello'));
$f = pick(1); var_dump($f('abc'));
$f = pick(2); var_dump($f(17, 5));
$f = pick(3); var_dump($f(3, 9));
$f = pick(4); var_dump($f(3, 9));
$f = pick(5); var_dump($f([1, 2, 3]));
$f = pick(6); var_dump($f('ab', 3));
var_dump(call_user_func('str' . 'tolower', 'ABC'));
echo implode(',', array_map('str' . 'len', ['a', 'bb', 'ccc'])), "\n";
