<?php
// A reference directly into an element of a null, undefined or false local does not create the array on the LLVM backend.
// issue: #999
$n = null; $r = &$n["a"]; $r = 1; var_export($n); echo "\n";
$s = &$u[0]; $s = 2; var_export($u); echo "\n";
function put(&$x) { $x = 3; }
$m = null; put($m[2]); var_export($m); echo "\n";
$f = false; $t = &$f["a"]; $t = 4; var_export($f); echo "\n";
