<?php
function f(string $t): string {
    $words = [];
    foreach (preg_split('/ +/', $t, -1, PREG_SPLIT_NO_EMPTY) as $w) {
        $l = strlen($w);
        if (!isset($words[$l])) { $words[$l] = 0; }
        ++$words[$l];
    }
    arsort($words, SORT_NUMERIC);
    $r = 1;
    foreach ($words as $length => $count) {
        $r -= $count;
        if ($r <= 0) { break; }
    }
    return str_repeat('x', $length);
}
echo f("aa bb c"), "\n";
