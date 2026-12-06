<?php
// Fused concat, `.=` and float formatting release every temp: memory stays flat.
function label(int $i, float $f, string $p): string { return $p . $i . ":" . $f . "/" . ($f * 3.7) . "{$i}" . strtoupper($p); }
function run(int $n): int
{
    $total = 0;
    for ($i = 0; $i < $n; $i++) {
        $s = label($i, $i * 0.125, "ab");
        $acc = "";
        for ($j = 0; $j < 8; $j++) { $acc .= $s . $j . ($j * 0.5) . ","; }
        $acc .= $acc;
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
