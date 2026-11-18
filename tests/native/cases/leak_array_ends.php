<?php
// 200k pops / shifts / unshifts of string and nested-array elements: flat memory
$m0 = memory_get_peak_usage();
$t = 0;
for ($i = 0; $i < 200000; $i++) {
    $a = ["s" . $i, "t" . $i, "u" . $i];
    $x = array_pop($a);
    $y = array_shift($a);
    array_unshift($a, "v" . $i, "w");
    $t = $t + strlen($x) + strlen($y) + count($a);
    $n = [[1, 2], [3], "k" => [4]];
    $z = array_pop($n);
    $w = array_shift($n);
    $t = $t + count($z) + count($w) + (array_key_last($n) === null ? 0 : 1);
}
echo $t, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
