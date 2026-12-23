<?php
// A string returned by reference from a closure held in a mixed variable reads as a number on the LLVM backend.
// issue: #1037
function ref(string $t): Closure { $s = str_repeat($t, 3); return function &() use (&$s) { global $g; $g = null; return $s; }; }
$g = [1];
$g = ref('r');
echo $g(), "\n";
