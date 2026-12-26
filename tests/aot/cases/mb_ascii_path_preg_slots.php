<?php

// The ASCII shortcut of mb_substr / mb_strlen answers as the full path does, and preg_* stays right while
// patterns alternate and nest (the match blocks are reused).

$texts = ['', 'a', 'YYYY-MM-DD[T]', 'héllo wörld', "mix \u{20AC} end"];
foreach ($texts as $s) {
    echo mb_strlen($s), ':';
    foreach ([[0, null], [1, null], [-2, null], [2, 3], [1, -1], [50, 2], [-50, 2], [0, 0]] as [$from, $len]) {
        echo '[', mb_substr($s, $from, $len), ']';
    }
    echo "\n";
}
mb_internal_encoding('UTF-16LE');
echo mb_strlen('abcd'), ' ', bin2hex(mb_substr('abcd', 1, 1)), "\n";
mb_internal_encoding('UTF-8');
echo mb_substr('abcd', 1, 2), ' ', mb_strlen('abcd', '8bit'), "\n";

$patterns = ['/^([A-Z]+)/', '/(\d)(\d)/', '/-(\w+)$/'];
for ($i = 0; $i < 4; $i++) {
    foreach ($patterns as $p) {
        preg_match($p, 'AB12-cd', $m);
        echo implode(',', $m), ' ';
    }
    echo "\n";
}
echo preg_replace_callback('/(\d)/', function (array $m): string {
    preg_match('/^([A-Z]+)/', 'XY', $a);
    preg_match('/(\d)(\d)/', '34', $b);
    preg_match('/(\d)/', '9', $c);
    return $m[1] . $a[1] . $b[2] . $c[1];
}, 'a1b2c3'), "\n";
