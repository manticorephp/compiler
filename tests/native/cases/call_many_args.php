<?php
// More than eight arguments of one class: stack-passed per AAPCS64 / SysV, in calls and in params (leaf, recursive,
// method, static, closure; floats past d7 / xmm7 among them).
function leaf(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $i, int $j, int $k): int
{
    return $a + 2 * $b + 3 * $c + 4 * $d + 5 * $e + 6 * $f + 7 * $g + 8 * $h + 9 * $i + 10 * $j + 11 * $k;
}
function mixed10(float $x0, int $a, float $x1, float $x2, string $s, float $x3, float $x4, float $x5, float $x6, float $x7,
    float $x8, int $b, float $x9, string $t): string
{
    return sprintf("%.1f %d %s %d %s", $x0 + $x1 + $x2 + $x3 + $x4 + $x5 + $x6 + $x7 + $x8 + $x9, $a + $b, $s, (int)($x8 * 10 + $x9), $t);
}
function nest(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $i, int $j): int
{
    if ($a <= 0) {
        return $j;
    }
    return nest($a - 1, $b, $c, $d, $e, $f, $g, $h, $i + 1, $j + $i) + leaf($a, $b, $c, $d, $e, $f, $g, $h, $i, $j, 1);
}
final class M
{
    public function __construct(public int $base) {}
    public function m(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $i, string $tag): string
    {
        return $tag . ($this->base + $a + $b + $c + $d + $e + $f + $g + $h + $i);
    }
    public static function s(string $a, string $b, string $c, string $d, string $e, string $f, string $g, string $h, string $i): string
    {
        return $a . $b . $c . $d . $e . $f . $g . $h . $i;
    }
}
echo leaf(1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11), "\n";
echo mixed10(0.5, 1, 1.0, 1.5, "s", 2.0, 2.5, 3.0, 3.5, 4.0, 4.5, 2, 5.0, "t"), "\n";
echo nest(5, 1, 2, 3, 4, 5, 6, 7, 8, 9), "\n";
$o = new M(100);
echo $o->m(1, 2, 3, 4, 5, 6, 7, 8, 9, "m="), "\n";
echo M::s("a", "b" . 1, "c", "d", "e", "f", "g", "h", "i" . 2), "\n";
$f = fn(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $i): int => $a * $i + $h;
echo $f(1, 2, 3, 4, 5, 6, 7, 8, 9), "\n";
$t = 0;
for ($n = 0; $n < 1000; $n++) {
    $t += leaf($n, 1, 1, 1, 1, 1, 1, 1, $n, 1, $n);
}
echo $t, "\n";
