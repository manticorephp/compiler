<?php
// Leak: a by-reference return of a local that was bound to another name by reference never frees it.
// issue: #1055
function &f() { $x = str_repeat("a", 100); $y = &$x; return $x; }
function run(): void {
    $n = 0;
    $start = memory_get_peak_usage();
    for ($i = 0; $i < 100000; $i++) { $n += strlen(f()); }
    echo $n, " ", memory_get_peak_usage() - $start < 4000000 ? "flat" : "grew", "\n";
}
run();
