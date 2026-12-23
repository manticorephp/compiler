<?php
// `f()->p = &$v` with an untyped receiver copies the value instead of binding the property to the variable on the LLVM backend.
// issue: #1042
class P { public $p = 0; }
class Q { public $p = 0; }
function f(array $os, int $i) { return $os[$i]; }
$os = [new P, new Q, 3];
$v = 1;
f($os, 1)->p = &$v;
$v = 2;
echo f($os, 1)->p, "\n";
