<?php
function sh(int $x): void {
    echo $x << 0, " ", $x << 1, " ", $x << 62, " ", $x << 63, " ", $x >> 0, " ", $x >> 1, " ", $x >> 62, " ", $x >> 63, "\n";
}
function cmps(int $x): void {
    echo $x < -4096 ? 1 : 0, $x < -4095 ? 1 : 0, $x <= -1 ? 1 : 0, $x == -1 ? 1 : 0, $x != -4095 ? 1 : 0, $x > -4096 ? 1 : 0, $x >= -2 ? 1 : 0;
    echo $x < 4095 ? 1 : 0, $x < 4096 ? 1 : 0, $x == 4095 ? 1 : 0, $x >= 4096 ? 1 : 0, $x == 0 ? 1 : 0, $x != 0 ? 1 : 0;
    echo 5 < $x ? 1 : 0, -5 > $x ? 1 : 0, 4096 <= $x ? 1 : 0, -4096 >= $x ? 1 : 0;
    echo $x == 9223372036854775807 ? 1 : 0, $x == -9223372036854775807 - 1 ? 1 : 0, "\n";
    if ($x < -3) { echo "a"; } else { echo "b"; }
    if (-3 <= $x) { echo "c"; } else { echo "d"; }
    if ($x == -4095) { echo "e"; }
    if ($x != 0 && $x > -4095) { echo "f"; }
    echo "\n";
}
function folded(): int {
    $a = 3; $b = 5; $r = 0;
    if ($a < $b) { $r += 1; }
    if ($a > $b) { $r += 100; }
    if ($a == 3) { $r += 10; }
    $c = $a * 4 + $b * 8 - 7;
    $d = $c % 7 + $c % 8 + ($c << 3) + ($c >> 1) + ($c & 6) + ($c | 9) + ($c ^ 5) + -$c + ~$c;
    return $r + $d + $a % 5 + 100 % $b;
}
function both(int $v): void { sh($v); cmps($v); }
both(0);
both(1);
both(-1);
both(2);
both(-2);
both(5);
both(-5);
both(4095);
both(4096);
both(4097);
both(-4095);
both(-4096);
both(-4097);
both(9223372036854775807);
both((-9223372036854775807 - 1));
both(123456789);
both(-123456789);
echo folded(), "\n";
