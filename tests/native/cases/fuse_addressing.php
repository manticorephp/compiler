<?php
// indexed loads / stores, shifted adds and bit-field extracts (Compile\Native\Fuse), with operands redefined in between
use function Runtime\Unsafe\{str_alloc, addr, load_i64, store_i64};

function bits(int $x): string
{
    return (($x >> 8) & 255) . ' ' . (($x >> 48) & 0xFFFF) . ' ' . (($x >> 63) & 1) . ' ' . (($x >> 60) & 255) . ' ' . (($x >> 1) & PHP_INT_MAX) . ' ' . (($x >> 4) & 5);
}
function table(int $n): int
{
    $s = str_alloc(64 * 8);
    $p = addr($s);
    for ($i = 0; $i < 64; $i++) { store_i64($p, $i << 3, $i * $n - 7); }
    $h = $n;
    for ($r = 0; $r < 40; $r++) {
        $h = ($h + load_i64($p, ($h >> 3 & 31) << 3)) & 0xFFFFFF;
        $h ^= load_i64($p, (32 + ($h & 31)) << 3);
        $k = $h & 7;
        $o = $k << 3;
        $k = $k + 1;
        $h = ($h + load_i64($p, $o) + $k) & 0xFFFFFF;
        store_i64($p, (16 + ($r & 15)) << 3, $h);
    }
    return $h;
}
/** @param float[] $a */
function floats(array $a, int $n): float
{
    $t = 0.0;
    for ($i = 0; $i + 1 < $n; $i++) { $a[$i] = $a[$i + 1] * 0.5 + $a[$i]; $t += $a[$i]; }
    return $t;
}
/** @param int[] $a */
function ints(array $a, int $n): int
{
    $t = 0;
    for ($i = 2; $i < $n; $i++) { $a[$i] = $a[$i - 2] + $a[$i - 1] * 4 + $i * 8; $t ^= $a[$i]; }
    return $t;
}
foreach ([0, 1, -1, 0x1234567890ABCDEF, PHP_INT_MIN, PHP_INT_MAX] as $x) { echo bits($x), "\n"; }
echo table(3), ' ', table(1001), "\n";
echo floats([1.5, 2.25, -3.0, 8.0, 0.125], 5), ' ', ints([1, 2, 0, 0, 0, 0, 0, 0], 8), "\n";
