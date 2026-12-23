<?php
// Binding a static or global name with `=&` to an array element writes through the old storage instead of rebinding it on the LLVM backend.
// issue: #1041
function s(): int { static $n = 5; $v = [21]; $n = &$v[0]; $n++; return $v[0]; }
function g(): int { global $gn; $v = [31]; $gn = &$v[0]; $gn++; return $v[0]; }
$gn = 7;
echo s(), "\n", g(), "\n", $gn, "\n";
