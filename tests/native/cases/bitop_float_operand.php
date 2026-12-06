<?php
// A float operand of a shift / bitwise operator converts to int (symfony AnsiColorMode::degradeHexColorToAnsi4).
function d(int $r, int $g, int $b): int
{
    return round($b / 255) << 2 | (round($g / 255) << 1) | round($r / 255);
}
function f(float $x): int { return $x << 1 | 1; }
function g(float $x): int { return ~$x & 0xff; }
echo d(255, 0, 255), ' ', d(10, 200, 30), ' ', f(3.0), ' ', g(2.0), ' ', 7.0 ^ 2, "\n";
