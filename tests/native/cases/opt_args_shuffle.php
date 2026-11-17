<?php
function f3(int $a, int $b, int $c): int { return $a * 100 + $b * 10 + $c; }
function f8(int $a, int $b, int $c, int $d, int $e, int $g, int $h, int $i): int {
    return $a + $b * 2 + $c * 3 + $d * 4 + $e * 5 + $g * 6 + $h * 7 + $i * 8;
}
function swap(int $a, int $b): int { return f3($b, $a, $a); }
function rot(int $a, int $b, int $c): int { return f3($b, $c, $a); }
function rot2(int $a, int $b, int $c): int { return f3($c, $a, $b); }
function rev8(int $a, int $b, int $c, int $d, int $e, int $g, int $h, int $i): int { return f8($i, $h, $g, $e, $d, $c, $b, $a); }
function keep(int $a, int $b, int $c): int { $x = f3($c, $b, $a); return $x + $a + $b + $c + f3($a, $b, $c); }
function many(int $a): int {
    $v0 = $a + 1; $v1 = $a + 2; $v2 = $a + 3; $v3 = $a + 4; $v4 = $a + 5; $v5 = $a + 6; $v6 = $a + 7; $v7 = $a + 8;
    $v8 = $a + 9; $v9 = $a + 10; $v10 = $a + 11; $v11 = $a + 12; $v12 = $a + 13; $v13 = $a + 14; $v14 = $a + 15;
    $v15 = $a + 16; $v16 = $a + 17; $v17 = $a + 18; $v18 = $a + 19; $v19 = $a + 20; $v20 = $a + 21; $v21 = $a + 22;
    $v22 = $a + 23; $v23 = $a + 24; $v24 = $a + 25; $v25 = $a + 26; $v26 = $a + 27; $v27 = $a + 28; $v28 = $a + 29;
    $r = f3($v0, $v1, $v2) + f3($v28, $v27, $v26) + f8($v3, $v4, $v5, $v6, $v7, $v8, $v9, $v10);
    $t = $v0 + $v1 + $v2 + $v3 + $v4 + $v5 + $v6 + $v7;
    $t = $t + $v8 + $v9 + $v10 + $v11 + $v12 + $v13 + $v14 + $v15;
    $t = $t + $v16 + $v17 + $v18 + $v19 + $v20 + $v21 + $v22;
    $t = $t + $v23 + $v24 + $v25 + $v26 + $v27 + $v28;
    return $r + $t + f3($v14, $v15, $v16);
}
function leafmany(int $a, int $b, int $c, int $d, int $e, int $g, int $h, int $i): int {
    $s = $a * $b + $c * $d + $e * $g + $h * $i;
    $t = $a - $i + ($b - $h) * ($c - $g) + $d - $e;
    return $s * 3 + $t + $a + $b + $c + $d + $e + $g + $h + $i;
}
echo swap(1, 2), " ", rot(1, 2, 3), " ", rot2(1, 2, 3), " ", rev8(1, 2, 3, 4, 5, 6, 7, 8), " ", keep(4, 5, 6), "\n";
echo many(0), " ", many(10), " ", leafmany(1, 2, 3, 4, 5, 6, 7, 8), " ", leafmany(-8, 7, -6, 5, -4, 3, -2, 1), "\n";
echo f3(f3(1, 2, 3) % 10, f3(4, 5, 6) % 10, f3(7, 8, 9) % 10), "\n";
