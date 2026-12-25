<?php
// `while ($i + 16 <= $n) { …; $i = $i + 16; }`: the body's step repeats the test's checked add (Gcse), so one check
// stays. It still throws at the bound, and a repeat on the overflow path of the first add is not taken from it.
function blocks(int $i, int $n): int
{
    $c = 0;
    while ($i + 16 <= $n) {
        $c = $c + 1;
        $i = $i + 16;
    }
    return $c * 100 + ($n - $i);
}
function twice(int $a, int $b): string
{
    try {
        $x = $a + $b;
    } catch (\ArithmeticError $e) {
        $x = 7;
        try {
            $x = $a + $b;
        } catch (\ArithmeticError $e) {
            return 'twice ' . $x . ' ' . $e->getMessage();
        }
    }
    return 'sum ' . $x . ' ' . ($a + $b);
}
function moved(int $a, int $b): int
{
    $x = $a + $b;
    $a = $a + 1;
    return $x * 1000 + $a + $b;
}
echo blocks(0, 100), ' ', blocks(5, 5), ' ', blocks(-40, 0), ' ', blocks(PHP_INT_MAX - 40, PHP_INT_MAX - 20), "\n";
try {
    echo blocks(PHP_INT_MAX - 40, PHP_INT_MAX), "\n";
} catch (\ArithmeticError $e) {
    echo $e->getMessage(), "\n";
}
echo twice(1, 2), "\n", twice(PHP_INT_MAX, 1), "\n", moved(3, 4), "\n";
