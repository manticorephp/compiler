<?php
function m(int $a, int $b): int { return $a % $b; }
function d(int $a, int $b): int { return intdiv($a, $b); }
function q(float $a, float $b): float { return $a / $b; }
echo m(7, -1), " ", m(7, 3), " ", m(PHP_INT_MIN, -1), " ", m(-7, 2), "\n";
echo d(7, 2), " ", d(-7, 2), " ", d(PHP_INT_MIN, 1), " ", q(1.0, 4.0), "\n";
echo m(1, 0), "\n";
