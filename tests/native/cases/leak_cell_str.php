<?php
// String payloads in cells: overwritten locals, temps, concat parts and casts stay flat.
function s(int $i): mixed { return $i % 3 === 0 ? "n" . $i : ($i % 3 === 1 ? $i : "x" . $i . "y"); }
function run(int $n): int
{
    $t = 0;
    $keep = "";
    for ($i = 0; $i < $n; $i++) {
        $a = s($i);
        $b = $a;
        $keep = "<" . $b . ">";
        $t = $t + strlen((string)$a) + strlen($keep);
        s($i);
        if ($a == "n0") { $t = $t + 1; }
    }
    return $t;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
