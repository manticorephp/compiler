<?php
// LLVM: a call through a `Closure` parameter that returns an int past 48 bits never frees the boxed result.
// issue: #1104
function run(Closure $f, int $n): void { for ($i = 0; $i < $n; $i++) { $x = $f(); } }
$f = fn () => 900000000000000;
run($f, 1000);
$m = memory_get_peak_usage();
run($f, 1000000);
echo memory_get_peak_usage() - $m < 4000000 ? "flat\n" : "grows\n";
