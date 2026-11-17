<?php
function hyp(float $a, float $b): float { return sqrt($a * $a + $b * $b); }
function mix(int $n, float $f): float { return $n * $f + $n / 4 - 1; }
function lerp(float $a, float $b, float $t): float { return $a + ($b - $a) * $t; }
echo 0.1 + 0.2, "\n";
echo 1e100, " ", 1.5e-7, " ", 0.0001, " ", 0.00001, " ", 1e14, " ", 1e15, "\n";
echo -0.0, " ", 1.0, " ", 100.0, " ", -2.5, " ", 1/3, "\n";
echo 123456789012345678.0, " ", 0.1 + 0.7, " ", 3.14159265358979, "\n";
$inf = 1e308 * 10;
$nan = $inf - $inf;
echo $inf, " ", -$inf, "\n";
echo $nan == $nan ? "eq" : "ne", " ", $nan != $nan ? "ne" : "eq", " ", $nan < 1.0 ? "lt" : "nlt", " ", $nan >= 1.0 ? "ge" : "nge", "\n";
echo hyp(3.0, 4.0), " ", mix(7, 1.5), " ", lerp(1.0, 3.0, 0.25), "\n";
echo (int)3.99, " ", (int)-3.99, " ", (float)7, " ", (bool)0.0 ? "t" : "f", "\n";
echo floor(2.7), " ", ceil(2.1), " ", abs(-4.5), " ", abs(-9), " ", floor(-0.5), "\n";
$x = 1.0;
for ($i = 0; $i < 10; $i++) { $x = $x * 1.5 - 0.25; }
echo $x, "\n";
$i = 3;
$y = $i * 0.5;
echo $y, " ", $i < 3.5 ? "less" : "more", " ", 2 == 2.0 ? "same" : "diff", "\n";
