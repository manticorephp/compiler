<?php
// `int % float-cell` truncates the divisor to 0 and throws "Modulo by zero" for 1.5.
// issue: #740
function g(mixed $v): mixed { return $v; }
$c = g(1.5);
try { var_dump(4 % $c); } catch (Throwable $e) { echo $e->getMessage(), "\n"; }
