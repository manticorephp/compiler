<?php
// get_defined_functions(): the stdlib bodies native compiles from source are php's internal functions, not the program's.
function mine_one() {}
$d = get_defined_functions();
echo count(array_intersect(['stripos', 'gc_enable', 'in_array', 'str_contains', 'array_map'], $d['internal'])), "\n";
var_dump($d['user']);
var_dump(function_exists('stripos'), function_exists('mine_one'), in_array('mine_one', $d['internal'], true));
