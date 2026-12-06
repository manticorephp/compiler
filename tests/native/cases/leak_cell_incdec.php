<?php
// ++ / -- on cells that own nothing (int, float, null, bool, numeric string) stay flat.
function step(mixed $x, int $k): mixed {
    for ($i = 0; $i < 6; $i++) { $x++; $x--; ++$x; }
    return $x;
}
function run(int $n): int {
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = step(null, 1);
        $b = step(1.5, 1);
        $c = step("7", 1);
        $d = step(true, 1);
        $e = step($i, 1);
        if ($a === 6 && $d === true) { $t = $t + 1; }
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(100000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
