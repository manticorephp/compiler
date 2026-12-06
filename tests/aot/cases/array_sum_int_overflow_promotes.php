<?php
// array_sum / array_product over an int list whose result overflows go on in float from that element, as php does.
$a = [];
foreach ([PHP_INT_MIN, -37000111, -30000090, PHP_INT_MAX] as $x) { $a[] = $x; }
var_dump(array_sum($a));
$b = [];
foreach ([PHP_INT_MAX, 3, 5, -7] as $x) { $b[] = $x; }
var_dump(array_product($b), array_sum($b));
$c = [];
foreach ([1, 2, 3] as $x) { $c[] = $x; }
var_dump(array_sum($c), array_product($c), array_sum($c) + 1);
