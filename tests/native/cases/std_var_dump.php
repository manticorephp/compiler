<?php
var_dump(1.5, 0.1 + 0.2, -0.0, 1e100, 2.5e-10, 100.0, 7.0E-10, -INF, NAN, PHP_INT_MAX, PHP_INT_MIN);
var_dump(["a" => 1, "b" => [1.25, "x", true, null], 3 => false]);
var_dump([]);
var_dump("multi\nline", "");
$m = [[1, 2], [3, [4, 5]]];
var_dump($m);
print_r([1.5, "s", [true, false, null], ["k" => ["z" => 9]]]);
echo "\n";
echo print_r(42, true), "|", print_r("str", true), "|", print_r(2.5, true), "\n";
print_r(false); print_r(null); print_r(true); echo "\n";
