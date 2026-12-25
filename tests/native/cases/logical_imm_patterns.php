<?php
// `& | ^` by a constant whose bits repeat in 32 / 16 / 8 / 4 / 2-bit elements (an arm64 logical immediate), and by near misses.
function masks(int $x): string
{
    return implode(' ', array_map('dechex', [
        $x & 0x3F0000003F, $x & 0x3F0000003F000000, $x & 0x00FF00FF00FF00FF, $x & 0x0F0F0F0F0F0F0F0F, $x & 0x3333333333333333,
        $x & 0x5555555555555555, $x | 0x0101010101010101, $x | 0x7E7E7E7E7E7E7E7E, $x ^ 0x1111111111111111, $x ^ ~0x0101010101010101,
        $x & ~0xFF00000000FF, $x & 0x00FF00FF00FF00FE, $x & 0x3F0000003E, $x | 0x0505050505050505, $x & 0xFFFFFF000000, $x & -16,
    ]));
}
foreach ([-1, 0, 0x0123456789ABCDEF, ~0x0123456789ABCDEF, PHP_INT_MIN, 0x5A5A5A5AA5A5A5A5 >> 1] as $x) {
    echo masks($x), "\n";
}
