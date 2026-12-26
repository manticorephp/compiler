<?php
// A call into a `@param int[]` function walks the whole array when it is held as cells, so a loop of such calls is quadratic.
// issue: #1115

/** @param int[] $xs */
function at(array $xs, int $i): int
{
    return $xs[$i];
}

/** @return float seconds for 2000 calls over an array of $n elements */
function cost(int $n): float
{
    $xs = [];
    foreach (range(0, $n - 1) as $i => $x) {
        $xs[$i] = $x;
    }
    $sum = 0;
    $t = hrtime(true);
    for ($k = 0; $k < 2000; $k++) {
        $sum += at($xs, $k % $n);
    }
    return (hrtime(true) - $t) / 1e9;
}

$small = cost(1000);
$big = cost(100000);
echo $big < 20 * $small + 0.01 ? "flat\n" : "grows with the array\n";
