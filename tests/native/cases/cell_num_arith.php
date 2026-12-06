<?php
// numericCell (int|float) arithmetic: every int/float combination, mixed with typed operands, negation, merges.
function f(bool $b): int|float { if ($b) return 10; return 2.5; }
function g(int $k): int|float { return $k > 0 ? $k * 3 : 0.5; }
function add(int|float $a, int|float $b): int|float { return $a + $b; }
function sub(int|float $a, int|float $b): int|float { return $a - $b; }
function mul(int|float $a, int|float $b): int|float { return $a * $b; }
foreach ([true, false] as $x) {
    foreach ([true, false] as $y) {
        $a = f($x);
        $b = f($y);
        echo $a + $b, " ", $a - $b, " ", $a * $b, "\n";
    }
}
$i = f(true);
$d = f(false);
echo $i + 1, " ", $d + 1, " ", 1 - $i, " ", 2.5 * $i, " ", $d * 4, "\n";
echo -$i, " ", -$d, " ", -(-$i), "\n";
echo g(4), " ", g(0), " ", g(4) + g(0), "\n";
echo add(1, 2), " ", add(1.5, 2), " ", sub(10, 0.25), " ", mul(3, 7), " ", mul(0.5, 0.5), "\n";
$m = 0;
for ($k = 0; $k < 5; $k++) {
    $m = $m + g($k);
}
echo $m, "\n";
$t = $i > 5 ? $i : $d;
echo $t, "\n";
echo $i / 4, " ", $d / 2, " ", $i % 3, "\n";
