<?php
function id(int $x): int { return $x; }
function many(int $s): int {
    $a = $s + 1; $b = $s + 2; $c = $s + 3; $d = $s + 4; $e = $s + 5; $f = $s + 6;
    $g = $s + 7; $h = $s + 8; $i = $s + 9; $j = $s + 10; $k = $s + 11; $l = $s + 12;
    $m = $s + 13; $n = $s + 14; $o = $s + 15; $p = $s + 16; $q = $s + 17; $r = $s + 18;
    $t = id($a) + id($b);
    $u = id($c * $d);
    return $a + $b + $c + $d + $e + $f + $g + $h + $i + $j + $k + $l + $m + $n + $o + $p + $q + $r + $t + $u + $s;
}
function hot(int $n): int {
    $a = 1; $b = 2; $c = 3; $d = 4; $e = 5; $f = 6; $g = 7; $h = 8; $i = 9; $j = 10; $k = 11; $l = 12;
    for ($x = 0; $x < $n; $x++) {
        $a += $b; $b += $c; $c += $d; $d += $e; $e += $f; $f += $g; $g += $h; $h += $i; $i += $j; $j += $k; $k += $l; $l += id($x);
        $a %= 1000; $b %= 1000; $c %= 1000; $d %= 1000; $e %= 1000; $f %= 1000;
        $g %= 1000; $h %= 1000; $i %= 1000; $j %= 1000; $k %= 1000; $l %= 1000;
    }
    return $a + $b * 2 + $c * 3 + $d * 4 + $e * 5 + $f * 6 + $g * 7 + $h * 8 + $i * 9 + $j * 10 + $k * 11 + $l * 12;
}
echo many(0), " ", many(100), "\n";
echo hot(50), "\n";
