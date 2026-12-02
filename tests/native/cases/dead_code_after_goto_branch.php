<?php
function f(array $a, &$pool, int $k): int {
    $n = 0;
    foreach ($a as $i => $v) {
        if ($k > 1) {
            goto done;
        }
        $n += 1;
        if ($v > 100) {
            goto done;
            if ($n > 1) {
                $pool[$i] = [$n, $v];
            }
            $pool[$i] = [$n];
        }
        done:
        $pool[$i] = [$i = count($pool)];
        $n += $v;
    }
    return $n;
}
$p = [];
echo f([1, 2, 300], $p, 0), " ", count($p), "\n";
$p = [];
echo f([1, 2, 3], $p, 2), " ", count($p), "\n";
function g(int $x): int {
    return $x + 1;
    if ($x > 3) {
        $z = [$x];
        return count($z);
    }
    return 0;
}
echo g(5), "\n";
