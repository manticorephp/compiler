<?php
// A generator whose every yield is unreachable (after a `return`) is typed by its return value, so the call is no Generator.
// issue: #764
function g0() { echo "start\n"; return 5; yield 1; }
$g = g0();
echo "made\n";
var_dump($g instanceof Generator);
var_dump($g->getReturn());
