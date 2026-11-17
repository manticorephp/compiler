<?php
function m(int $a, int $b): int { return $a % $b; }
function d(int $a, int $b): int { return intdiv($a, $b); }
function q(float $a, float $b): float { return $a / $b; }
try { echo m(5, 0), "\n"; } catch (DivisionByZeroError $e) { echo "1 ", $e->getMessage(), "\n"; }
try { echo d(5, 0), "\n"; } catch (DivisionByZeroError $e) { echo "2 ", $e->getMessage(), "\n"; }
try { echo q(5.0, 0.0), "\n"; } catch (DivisionByZeroError $e) { echo "3 ", $e->getMessage(), "\n"; }
try { echo d(PHP_INT_MIN, -1), "\n"; } catch (ArithmeticError $e) { echo "4 ", $e->getMessage(), "\n"; }
try { echo d(PHP_INT_MIN, -1), "\n"; } catch (DivisionByZeroError $e) { echo "no\n"; } catch (Error $e) { echo "5 ", $e->getMessage(), "\n"; }
echo m(7, -1), " ", m(PHP_INT_MIN, -1), "\n";
$s = 0;
for ($i = -3; $i < 4; $i++) {
    try {
        $s += intdiv(100, $i);
    } catch (DivisionByZeroError $e) {
        $s += 1000;
    }
}
echo $s, "\n";
