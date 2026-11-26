<?php
// array_sum over an int list whose sum overflows wraps natively instead of promoting to float.
// issue: #826
// @native
$a = [];
foreach ([PHP_INT_MIN, -37000111, -30000090, PHP_INT_MAX] as $x) { $a[] = $x; }
var_dump(array_sum($a));
