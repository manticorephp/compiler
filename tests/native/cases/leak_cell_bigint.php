<?php
// BIGINT cells: temps, overwritten locals, returns and discarded results stay flat.
function big(int $i): int|float { return $i === -1 ? 0.5 : $i + 4611686018427387904; }
function pass(int|float $v): int|float { return $v; }
function run(int $n): int
{
    $keep = 0;
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        $a = big($i);
        $b = $a - $i;
        $keep = pass($b);
        big($i);
        $c = $a + 1;
        if ($c > $b) { $total = $total + 1; }
    }
    return $total;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
