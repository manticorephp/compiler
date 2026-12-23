<?php
// `f() ?? null` loses the closure when `f` returns its own local closure by reference on the LLVM backend.
// issue: #1049
function &f(int $i) { $s = str_repeat('s', 30) . $i; $x = function () use ($s) { return $s; }; return $x; }
$r = f(3) ?? null;
echo $r(), "\n";
