<?php
// `$r = &f()` where `f` returns its own local by reference never frees the value and its reference box on the LLVM backend.
// issue: #1045
function &f() { $x = str_repeat('l', 3000); return $x; }
function once(): int { $r = &f(); return strlen($r); }
for ($i = 0; $i < 100; $i++) { once(); }
$b = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { once(); }
echo memory_get_peak_usage() - $b < 12000000 ? "flat\n" : "grew\n";
