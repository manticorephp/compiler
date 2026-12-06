<?php
// A float held in a cell passed to an int parameter is the coerced int (it read 0).
function f(int $x): int { return $x; }
$a = [2.0, 'k' => 3];
echo f($a[0]), "\n";
$m = [1, 2.0];
foreach ($m as $v) { echo f($v), "\n"; }
