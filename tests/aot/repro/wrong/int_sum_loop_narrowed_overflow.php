<?php
// A loop-carried sum returned as int|float is narrowed to int, so overflow throws ArithmeticError instead of becoming a float.
// issue: #745
function sum(int $n): int|float {
    $s = 0;
    for ($i = 0; $i < $n; $i++) { $s = $s + 4611686018427387904; }
    return $s;
}
var_dump(sum(1));
var_dump(sum(3));
