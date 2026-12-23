<?php
// A closure returned by a call in an arm of a ternary is never released on the LLVM backend: `$c = $x ? mk() : null`.
// issue: #1046
function mk(): Closure { $s = str_repeat('x', 3000); return function () use ($s) { return $s; }; }
function once(int $i): int { $c = $i >= 0 ? mk() : null; return $c === null ? 0 : strlen($c()); }
for ($i = 0; $i < 100; $i++) { once($i); }
$b = memory_get_peak_usage();
for ($i = 0; $i < 20000; $i++) { once($i); }
echo memory_get_peak_usage() - $b < 12000000 ? "flat\n" : "grew\n";
