<?php
// Under --memory=rc a string local reassigned in a loop never drops its previous value.
// issue: #715
// @memory rc
function run(int $n): void { for ($i = 0; $i < $n; $i++) { $t = strtoupper("ab") . str_repeat("x", 100); } }
run(1000);
$m0 = memory_get_peak_usage();
run(200000);
echo (memory_get_peak_usage() - $m0) < 1000000 ? "flat\n" : "grows\n";
