<?php
// A bool by-reference parameter the body captures by reference keeps an int argument as an int (php coerces it to bool).
// issue: #1193
function keep(array &$fs, bool &$x): void { $fs[] = function () use (&$x) { return $x; }; }
$fs = [];
$v = 5;
keep($fs, $v);
var_dump($v, $fs[0]());
