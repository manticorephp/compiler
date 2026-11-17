<?php
// Float constants inside call-free loops (LICM), a frameless leaf doing float math, many live floats.
function poly(float $x): float
{
    return ((3.25 * $x - 1.125) * $x + 0.0625) * $x - 7.5;
}
function newton(float $a): float
{
    $x = $a;
    for ($i = 0; $i < 30; $i++) {
        $x = 0.5 * ($x + $a / $x);
    }
    return $x;
}
function horner(int $n): float
{
    $s = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $x = $i * 0.001;
        $s = $s + ((2.75 * $x + 1.5) * $x - 0.33) * $x + 1.0e-3;
    }
    return $s;
}
function wide(float $a, float $b, float $c, float $d): float
{
    $p = $a * 1.1;
    $q = $b * 2.2;
    $r = $c * 3.3;
    $s = $d * 4.4;
    $t = $a + $b;
    $u = $c + $d;
    $v = $a - $d;
    $w = $b - $c;
    $e = $p * $q;
    $f = $r * $s;
    $g = $t * $u;
    $h = $v * $w;
    $i = $p + $r;
    $j = $q + $s;
    $k = $t - $v;
    $l = $u - $w;
    $m = $e + $f;
    $n = $g + $h;
    $o = $i * $j;
    $z = $k * $l;
    return $p + $q + $r + $s + $t + $u + $v + $w + $e + $f + $g + $h + $i + $j + $k + $l + $m + $n + $o + $z;
}
function acrossCalls(int $n): float
{
    $a = 1.5;
    $b = 2.5;
    $c = 0.0;
    for ($i = 0; $i < $n; $i++) {
        $c = $c + poly($a) + newton($b);
        $a = $a + 0.25;
        $b = $b * 1.5;
    }
    return $a + $b + $c;
}
echo poly(2.0), " ", poly(-0.5), " ", newton(2.0), " ", newton(1e10), "\n";
echo horner(1000), " ", horner(0), "\n";
echo wide(1.0, 2.0, 3.0, 4.0), " ", wide(-0.5, 0.25, 8.0, -3.0), "\n";
echo acrossCalls(5), "\n";
