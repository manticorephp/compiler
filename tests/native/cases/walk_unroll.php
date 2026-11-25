<?php
// in_array / array_sum / implode over packed and hashed arrays of 0..9 elements: the four-at-a-time walk and its tail
for ($n = 0; $n <= 9; $n++) {
    $p = [];
    $h = [];
    $s = [];
    for ($i = 0; $i < $n; $i++) {
        $p[] = $i * 3;
        $h["k$i"] = $i * 3;
        $s[] = "s$i";
    }
    unset($h["k0"]);
    $hits = 0;
    for ($v = -1; $v <= 3 * $n; $v++) {
        $hits += in_array($v, $p, true) ? 1 : 0;
        $hits += in_array($v, $h, true) ? 10 : 0;
    }
    echo $n, ' ', $hits, ' ', array_sum($p), ' ', array_sum($h), ' ', implode(',', $s), ' ', in_array("s" . ($n - 1), $s, true) ? 'y' : 'n', "\n";
}
