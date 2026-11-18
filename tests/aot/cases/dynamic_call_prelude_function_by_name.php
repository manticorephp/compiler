<?php
// A prelude function reached only through a name held in a variable or a callable argument.
$a = [5, 3, 1];
$s = "array_reverse";
echo implode(",", $s($a)), "\n";
$u = "usort";
$u($a, fn($x, $y) => $x <=> $y);
echo implode(",", $a), "\n";
echo implode(",", call_user_func('array_reverse', $a)), "\n";
echo implode(",", array_map('array_sum', [[1, 2], [3]])), "\n";
$f = true ? 'ksort' : 'krsort';
$m = ['b' => 1, 'a' => 2];
$f($m);
echo implode(",", array_keys($m)), "\n";
