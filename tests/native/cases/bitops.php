<?php
function sh(int $a, int $b): int { return $a << $b; }
function sr(int $a, int $b): int { return $a >> $b; }
$x = 0xF0F0;
echo $x & 0xFF, " ", $x | 0x0F, " ", $x ^ 0xFFFF, " ", ~$x, " ", ~0, "\n";
echo 1 << 62, " ", 1 << 63, " ", 9223372036854775807 << 1, " ", -1 >> 3, " ", -256 >> 4, "\n";
echo sh(1, 3), " ", sh(1, 64), " ", sh(5, 100), " ", sr(-8, 1), " ", sr(-8, 64), " ", sr(8, 200), " ", sr(8, 63), "\n";
$y = 12345;
$y <<= 4; $y >>= 2; $y &= 0xFFF; $y |= 0x1000; $y ^= 0x55;
echo $y, "\n";
