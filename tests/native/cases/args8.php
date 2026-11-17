<?php
function f8(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h): int {
    return $a - $b + $c * 2 - $d + $e * 3 - $f + $g * 4 - $h;
}
function g2(int $x, int $y): int { return $x * 10 + $y; }
echo f8(1, 2, 3, 4, 5, 6, 7, 8), "\n";
echo f8(g2(1, 2), g2(3, 4), f8(1, 1, 1, 1, 1, 1, 1, 1), 4, g2(5, 6), 6, g2(f8(8, 7, 6, 5, 4, 3, 2, 1), 7), 8), "\n";
echo g2(g2(g2(1, 2), 3), g2(4, 5)), "\n";
