<?php
// Overwriting a static property typed bare `array` never releases the old array.
// issue: #761
class S { public static array $l = [1]; }
function run(int $n): void {
    for ($i = 0; $i < $n; $i++) { S::$l = ["x" . $i]; }
}
run(1000);
$m0 = memory_get_peak_usage();
run(200000);
echo (memory_get_peak_usage() - $m0) < 1000000 ? "flat\n" : "grows\n";
