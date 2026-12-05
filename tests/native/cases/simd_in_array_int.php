<?php
// in_array over packed int lists of every length 0..39 (the eight-word vector test, the four-word tail, one by one), strict and loose, edge words
$out = [];
for ($n = 0; $n < 40; $n++) {
    $h = [];
    for ($i = 0; $i < $n; $i++) { $h[] = $i * 3 - 7; }
    $s = '';
    for ($x = -10; $x < 3 * $n; $x++) { $s .= in_array($x, $h, true) ? '1' : '0'; $s .= in_array($x, $h) ? '1' : '0'; }
    $out[] = crc32($s);
}
$h = [PHP_INT_MIN, -1, 0, 1, PHP_INT_MAX, 0x100000000, 0xFFFFFFFF, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13];
foreach ([PHP_INT_MIN, PHP_INT_MAX, 0x1FFFFFFFF, 0x100000000, 0xFFFFFFFF, 0xFFFFFFFE, 13, 14, -2] as $x) { $out[] = in_array($x, $h, true) ? 'y' : 'n'; }
echo implode(',', $out), "\n";
