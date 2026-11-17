<?php
// Constant folding / CSE / immediates must leave float semantics alone: -0.0, NaN, inf, int/int division.
function signs(float $x): string
{
    $a = $x + 0.0;
    $b = $x * 1.0;
    $c = $x - $x;
    $d = $x * 0.0;
    return $a . " " . $b . " " . $c . " " . $d;
}
function nancmp(float $n): string
{
    $r = "";
    $r = $r . (1.0 > $n ? "T" : "F") . (2.0 <= $n ? "T" : "F") . ($n < 3.0 ? "T" : "F");
    $r = $r . ($n == $n ? "T" : "F") . ($n != $n ? "T" : "F") . ($n >= $n ? "T" : "F");
    $lt = $n < 0.0;
    $ge = $n >= 0.0;
    $r = $r . ($lt ? "T" : "F") . ($ge ? "T" : "F");
    if (!($n > 0.0)) {
        $r = $r . "!";
    }
    return $r;
}
$seven = 7;
$two = 2;
echo $seven / $two, " ", 7 / 2, " ", 6 / 3, " ", $seven % $two, "\n";
echo 0.1 * 3, " ", 0.1 + 0.1 + 0.1, " ", 1e16 + 1.0, " ", (1e16 + 1.0) - 1e16, "\n";
echo signs(-0.0), "|", signs(2.5), "|", signs(-1e300), "\n";
$inf = 1e308 * 10;
echo nancmp($inf - $inf), " ", nancmp(1.5), " ", nancmp(-1.5), "\n";
$k = 3;
$f = $k * 1.0;
$g = $k * 1.0;
echo $f + $g, " ", $f === $g ? "same" : "diff", " ", (int)($k * 2.5), " ", 5 * 0.2 == 1.0 ? "one" : "notone", "\n";
$m = 1000003;
$big = $m * $m;
echo $big, " ", $big * 1.0, " ", $big / $m, " ", $big % 97, "\n";
