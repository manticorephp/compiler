<?php
// BIGINT constants inside literals (arena or heap) leak no boxes.
function run(int $n): int {
    $t = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = [9223372036854775806, 2.5, "x", $i];
        $b = ["k" => 4611686018427387904, "j" => [9223372036854775000, 1]];
        $t = $t + count($a) + count($b);
        $c = $a[0];
        if ($c > $i) { $t = $t + 1; }
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(300000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
