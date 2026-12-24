<?php
// A by-reference closure that returns its by-reference captured array leaks the array on every call on the LLVM backend.
// issue: #1044
function once(int $i): int { $w = [str_repeat('s', 3000), $i]; $f = function &() use (&$w) { return $w; }; $r = $f(); return strlen($r[0]); }
for ($i = 0; $i < 100; $i++) { once($i); }
$b = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { once($i); }
echo memory_get_peak_usage() - $b < 12000000 ? "flat\n" : "grew\n";
