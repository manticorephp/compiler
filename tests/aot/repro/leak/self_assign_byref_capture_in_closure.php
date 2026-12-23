<?php
// A closure that assigns a by-reference captured variable to itself leaks the value once it is replaced.
// issue: #1007
function f(?string $a) { $c = function () use (&$a) { $a = $a; $a = null; }; $c(); return $a; }
function spin(int $c) { for ($i = 0; $i < $c; $i++) { f(str_repeat("z", 4000)); } }
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
