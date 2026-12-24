<?php
// Leak: a by-reference function that returns a local from a try with a finally block never frees it.
// issue: #1053
function &f(int $i) { $x = str_repeat("a", 100); try { return $x; } finally { $i++; } }
function run(): void {
    $n = 0;
    $start = memory_get_peak_usage();
    for ($i = 0; $i < 100000; $i++) { $n += strlen(f($i)); }
    echo $n, " ", memory_get_peak_usage() - $start < 4000000 ? "flat" : "grew", "\n";
}
run();
