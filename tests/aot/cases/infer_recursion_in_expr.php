<?php
// untyped functions whose recursion sits inside an expression, or is mutual: typed from their other returns
function down(int $n) {
    if ($n === 0) { throw new Exception("bottom"); }
    return down($n - 1) + 1;
}
function sum(int $n) {
    if ($n === 0) { return 0; }
    return $n + sum($n - 1);
}
function isEven(int $n) { if ($n === 0) { return true; } return isOdd($n - 1); }
function isOdd(int $n) { if ($n === 0) { return false; } return isEven($n - 1); }
function fact($n) { return $n <= 1 ? 1 : $n * fact($n - 1); }
function cat(int $n) { if ($n === 0) { return 0; } return cat($n - 1) . "x"; }
function fl(int $n) { if ($n === 0) { return 0.5; } return fl($n - 1) * 2; }
try { down(10); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
echo sum(100), "\n";
var_dump(isEven(10), isOdd(7));
echo fact(10), "\n";
var_dump(cat(3));
var_dump(fl(3));
