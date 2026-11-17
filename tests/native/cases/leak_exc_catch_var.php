<?php
// The catch variable takes the thrown object's +1; overwriting it each iteration frees the last one.
function run(int $n): int
{
    $c = 0;
    for ($i = 0; $i < $n; $i++) {
        try {
            throw new RuntimeException(str_repeat("m", 400) . $i);
        } catch (RuntimeException $e) {
            $c += strlen($e->getMessage());
        }
        try {
            throw new LogicException(str_repeat("q", 400) . $i);
        } catch (LogicException) {
            $c++;
        }
    }
    return $c;
}
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(40000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
