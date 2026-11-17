<?php
// Cross-block CSE: operand redefined on one path, loop-carried values, NaN / -0.0 repeats, CSE'd value across a call.
function join_redef(int $a, int $b, int $c): int
{
    $p = $a * $b + 7;
    if ($c > 0) {
        $a = $a + 1;
    }
    $q = $a * $b + 7;
    return $p * 1000 + $q;
}
function join_redef_else(int $a, int $b, int $c): int
{
    if ($c > 0) {
        $p = $a * $b;
    } else {
        $a = $a + 5;
        $p = $a * $b;
    }
    return $p + $a * $b;
}
function loop_changes(int $n): int
{
    $x = 3;
    $s = 0;
    for ($i = 0; $i < $n; $i++) {
        $t = $x * $x + 1;
        $s += $t;
        $x = $x + 2;
        $u = $x * $x + 1;
        $s += $u;
    }
    return $s;
}
function loop_carried_float(int $n): float
{
    $x = 0.5;
    $y = 0.25;
    for ($i = 0; $i < $n; $i++) {
        $a = $x * $x + $y * $y;
        $t = $x * $x - $y * $y + 0.1;
        $y = 2.0 * $x * $y + 0.05;
        $x = $t;
        if ($a > 4.0) {
            break;
        }
    }
    return $x + $y;
}
function nan_negzero(float $z): string
{
    $n = $z - $z;
    $a = $n * 1.0;
    if ($z > 0.0) {
        $b = $n * 1.0;
    } else {
        $b = $n * 1.0;
    }
    $m = -$z * 0.0;
    $m2 = -$z * 0.0;
    $r = ($a == $b ? 'eq' : 'ne') . ($m == $m2 ? 'eq' : 'ne');
    return $r . (1.0 / ($z * 0.0 + 1.0)) . (string) ($m);
}
function ext(int $x): int
{
    return $x * 3 + 1;
}
function across_call(int $a, int $b): int
{
    $p = $a * $b + $a;
    $r = ext($a);
    $q = $a * $b + $a;
    $r2 = ext($b);
    $w = $a * $b + $a;
    return $p + $q + $w + $r * $r2;
}
function across_call_f(float $a, float $b): float
{
    $p = $a * $b - $a;
    $r = ext(7);
    $q = $a * $b - $a;
    return $p + $q + $r;
}
function diamond(int $a, int $b, int $c): int
{
    $k = $a * $b;
    if ($c > 1) {
        $m = $a * $b + 1;
    } else {
        $m = $a * $b + 2;
    }
    return $k + $m + $a * $b;
}
echo join_redef(3, 4, 1), " ", join_redef(3, 4, 0), "\n";
echo join_redef_else(3, 4, 1), " ", join_redef_else(3, 4, 0), "\n";
echo loop_changes(10), "\n";
echo loop_carried_float(10), "\n";
echo nan_negzero(1.5), " ", nan_negzero(-2.5), "\n";
echo across_call(5, 6), "\n";
echo across_call_f(1.5, 2.5), "\n";
echo diamond(3, 4, 0), " ", diamond(3, 4, 5), "\n";
function nan_cmp(float $z): string
{
    $n = $z - $z;
    $a = $n * 1.0;
    $r = $a == $a ? 'eq' : 'ne';
    if ($z > 1.0) {
        $b = $n * 1.0;
        $r .= $b < 0.0 ? 'lt' : 'nlt';
        $r .= $b >= 0.0 ? 'ge' : 'nge';
    }
    $c = $n * 1.0;
    return $r . ($c != $a ? 'ne' : 'eq');
}
echo nan_cmp(INF), " ", nan_cmp(2.0), " ", nan_cmp(0.5), "\n";
