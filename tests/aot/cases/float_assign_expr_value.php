<?php
// The value of a float assignment expression is the float: `floor($y = 2.5)`, `($w = $z * 2) + 1.0`, a compare.
function g(float $z) {
    $a = floor($y = $z);
    var_dump($a, $y);
    var_dump(sqrt($w = $z * 2), $w);
    var_dump(($v = $z) != floor($v));
    var_dump(($u = $z * 2) + 1.0);
    $arr = [];
    $arr[] = ($t = $z / 4);
    var_dump($arr, $t);
}
g(2.5);
g(3.0);
