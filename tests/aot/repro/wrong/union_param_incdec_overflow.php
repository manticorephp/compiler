<?php
// ++ / -- on an int|float parameter at PHP_INT_MAX / PHP_INT_MIN throws ArithmeticError, php yields a float.
// issue: #744
function inc(int|float $a): int|float { $a++; return $a; }
function dec(int|float $a): int|float { $a--; return $a; }
var_dump(inc(PHP_INT_MAX));
var_dump(dec(PHP_INT_MIN));
var_dump(inc(5));
