<?php
// int / int under a float consumer (computed in doubles when the leaves are in range), int|float loop accumulators
function micro(int $n): float { $s = 0.0; for ($i = 0; $i < $n; $i++) { $s += $i / ($i % 7 + 1) + ($i * 3) / 2; } return $s; }
function negs(int $a, int $b): float { $s = -0.0; $s += $a / $b; return $s; }
function inv(int $a, int $b, int $c): float { return 1.0 / ($a * ($a + 1) / 2 + $b + $c); }
function mixed3(int $a, int $b): float { return 0.5 * ($a / $b - $b / $a) + 2 * $a / 3; }
function zero(int $a, int $b): float { try { return 1.5 + $a / $b; } catch (DivisionByZeroError $e) { return -1.0; } }
function acc(int $n) { $s = 0; for ($i = 1; $i <= $n; $i++) { $s += $i / 4; } return $s; }
function acc2(int $n) { $t = 0; for ($i = 1; $i <= $n; $i++) { $t = $t + 12 / $i; if ($t > 100) { $t = $t - 100; } } return $t; }
var_dump(micro(1000), micro(1));
foreach ([[0, -5], [0, 5], [-0, -1], [7, -7], [-6, 4], [PHP_INT_MAX, 3], [PHP_INT_MIN, -1], [PHP_INT_MIN, 2], [9007199254740993, 1], [3, 9007199254740993], [1 << 51, 3]] as [$a, $b]) {
    var_dump(negs($a, $b), zero($a, $b), mixed3($a === 0 ? 1 : $a, $b));
}
var_dump(inv(10, 2, 3), inv(1000000, -5, 0), inv(1 << 30, 1, 1));
try { inv(-1, 0, 0); } catch (DivisionByZeroError $e) { echo $e->getMessage(), "\n"; }
var_dump(zero(5, 0), acc(10), acc(8), acc2(50), acc2(7));
var_dump(1 / (PHP_INT_MAX / 7 + 1) * 1.0);
function negz(int $a, int $b): float { $z = 0.0; $z = $z * -1.0; return $z + $a / $b; }
var_dump(negz(0, -3), negz(0, 3), negz(-3, 3));
