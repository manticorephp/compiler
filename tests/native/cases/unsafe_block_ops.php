<?php
// The native lowering of each `Runtime\Unsafe\…16` op against its definition, over every byte value.
use function Runtime\Unsafe\{addr, str_alloc, find16, count16, replace16, reverse16, lookup16, map16};
$all = '';
$table = '';
for ($i = 0; $i < 256; $i++) {
    $all .= chr($i);
    $table .= chr($i * 7 + 3 & 255);
}
$out = str_alloc(256);
$o = addr($out);
$p = addr($all);
$t = addr($table);
$sum = 0;
for ($i = 0; $i < 256; $i = $i + 16) {
    map16($o, $p, $i, $i, $t);
    $sum = $sum + find16($p, $i, $i + 5) * 100 + count16($p, $i, $i + 9 | 1024) + find16($p, $i, $i + 16);
}
echo $out === substr($table, 0, 128) . str_repeat("\xff", 128) ? 'map ok' : 'map ' . bin2hex($out), ' ', $sum, "\n";
map16($o, $o, 3, 3, $t);
echo bin2hex(substr($out, 0, 24)), "\n";
$six = str_repeat("\x00\x3f\x20\x1f\x01\x3e\x10\x2f", 2);
$q = addr($six);
lookup16($o, $q, 1, 0, $t);
reverse16($o, $p, 20, 200);
replace16($o, $p, 48, 50, 0x1FF);
echo bin2hex(substr($out, 0, 64)), "\n";
