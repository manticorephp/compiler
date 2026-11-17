<?php
// A string-building loop keeps memory flat: every temp and overwritten value is released.
function piece(int $i): string { return "item-" . $i . "-" . ($i * 0.5); }
function run(int $n): int
{
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        $s = piece($i);
        $t = strtoupper($s) . str_repeat("x", 100);
        $acc = "";
        for ($j = 0; $j < 10; $j++) { $acc = $acc . $t; }
        $total = $total + strlen($acc);
    }
    return $total;
}
$m0 = memory_get_peak_usage();
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
