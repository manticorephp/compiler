<?php
// Leak: a by-reference __get that returns a local never frees it.
// issue: #1056
class M { function &__get($n) { $x = str_repeat("a", 100); return $x; } }
function run(): void {
    $n = 0;
    $start = memory_get_peak_usage();
    for ($i = 0; $i < 100000; $i++) { $n += strlen((new M)->p); }
    echo $n, " ", memory_get_peak_usage() - $start < 4000000 ? "flat" : "grew", "\n";
}
run();
