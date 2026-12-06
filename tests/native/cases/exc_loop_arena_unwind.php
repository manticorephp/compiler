<?php
// A throw out of a resetting loop: the pad restores the loop's arena mark before the handler runs.
function inner(int $k): int
{
    $t = 0;
    for ($j = 0; $j < 10; $j++) {
        $s = "x" . $j . "-" . $k;
        $t += strlen($s);
        if ($j === 5 && $k % 2 === 0) {
            throw new RuntimeException("r");
        }
    }
    return $t;
}
function run(int $n): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        try {
            for ($j = 0; $j < 5; $j++) {
                $s = "v" . $j . "/" . $i;
                $c += strlen($s);
                if ($j === 3) {
                    $c += inner($i);
                }
            }
        } catch (RuntimeException $e) {
            $c++;
        }
    }
    return $c;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
