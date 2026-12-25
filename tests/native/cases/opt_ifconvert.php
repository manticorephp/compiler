<?php
// A branch that only picks a value becomes a conditional select; an arm that may fault, raise or be seen to run stays behind its branch.
function lohi(int $cp, bool $le): string {
    $s = '';
    for ($i = 0; $i < 2; $i++) { $b = $le ? $cp : $cp >> 8; $s .= chr($b & 255); $le = !$le; }
    return bin2hex($s);
}
function rel(int $a, int $b): string {
    $r = [];
    $x = $a < $b ? $a : $b; $r[] = $x;
    $x = $a > $b ? $a : $b; $r[] = $x;
    $x = $a <= $b ? 1 : 2; $r[] = $x;
    $x = $a >= $b ? $a ^ 5 : ~$b; $r[] = $x;
    $x = $a === $b ? $a & 7 : $b | 8; $r[] = $x;
    $x = $a !== $b ? 0 : 1; $r[] = $x;
    $y = $a; if ($b === 0) { $y = 9; } $r[] = $y;
    $y = $b; if ($a > 1000) { $y = $a >> 3; } $r[] = $y;
    $y = $b; if ($a > 1 << 40) { $y = 77; } else { $y = $a; } $r[] = $y;
    return implode(' ', $r);
}
function picky(int $a, int $b, array $v, string $s): string {
    $q = $b !== 0 ? intdiv($a, $b) : -1;
    $m = $b !== 0 ? $a % $b : -1;
    $p = $a < PHP_INT_MAX ? $a + 1 : $a;
    $e = $b < count($v) ? $v[$b] : -2;
    $c = $b < strlen($s) ? ord($s[$b]) : -3;
    $h = $b >= 0 ? 1 << $b : 0;
    return "$q $m $p $e $c $h";
}
function say(string $w): int { echo $w, ' '; return strlen($w); }
function calls(bool $f): int { $x = $f ? say('yes') : say('n'); $y = 0; if (!$f) { $y = say('only'); } return $x * 10 + $y; }
// more live values than registers: the operands of a select are spilled
function many(int $a, int $b): int {
    $v0 = $a + 1; $v1 = $a + 2; $v2 = $a + 3; $v3 = $a + 4; $v4 = $a + 5; $v5 = $a + 6; $v6 = $a + 7; $v7 = $a + 8;
    $w0 = $b + 1; $w1 = $b + 2; $w2 = $b + 3; $w3 = $b + 4; $w4 = $b + 5; $w5 = $b + 6; $w6 = $b + 7; $w7 = $b + 8;
    $sum = 0;
    for ($i = 0; $i < 3; $i++) {
        $p0 = $v0 < $w7 ? $v1 : $w6; $p1 = $v2 > $w5 ? $v3 : $w4; $p2 = $v4 === $w3 ? $v5 : $w2; $p3 = $v6 <= $w1 ? $v7 : $w0;
        $sum += $p0 * 2 + $p1 * 3 + $p2 * 5 + $p3 * 7 + $v0 + $v1 + $v2 + $v3 + $v4 + $v5 + $v6 + $v7 - $w0 - $w1 - $w2 - $w3 - $w4 - $w5 - $w6 - $w7;
        $t = $v0; $v0 = $w0; $w0 = $t; $v7 = $w7 - $i;
    }
    return $sum;
}
function boxed(int $n): mixed { $x = $n > 1 ? 10 : 20; $m = $n === 2 ? null : $x; return $m; }
function isNan_(float $f): int { $x = $f < 1.0 ? 1 : 2; $y = $f == $f ? 3 : 4; return $x * 10 + $y; }
echo lohi(0x1234, true), ' ', lohi(0x1234, false), "\n";
foreach ([[1, 2], [2, 1], [3, 3], [-5, 0], [PHP_INT_MAX, PHP_INT_MIN], [1 << 41, 6]] as [$a, $b]) { echo rel($a, $b), "\n"; }
foreach ([[17, 0], [17, 2], [PHP_INT_MAX, 3], [PHP_INT_MIN, 62]] as [$a, $b]) { echo picky($a, $b, [7, 8, 9], 'abc'), "\n"; }
echo calls(true), "\n", calls(false), "\n";
echo many(1, 5), ' ', many(40, -3), ' ', many(6, 6), "\n";
var_dump(boxed(1), boxed(2), boxed(3));
echo isNan_(0.5), ' ', isNan_(2.0), ' ', isNan_(NAN), "\n";
