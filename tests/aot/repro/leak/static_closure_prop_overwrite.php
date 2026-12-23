<?php
// Overwriting a static property that holds a closure never releases the old closure on the LLVM backend.
// issue: #1048
class S { public static ?Closure $c = null; }
function mk(): Closure { $s = str_repeat('x', 3000); return function () use ($s) { return $s; }; }
for ($i = 0; $i < 100; $i++) { S::$c = mk(); }
$b = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { S::$c = mk(); }
echo memory_get_peak_usage() - $b < 12000000 ? "flat\n" : "grew\n";
