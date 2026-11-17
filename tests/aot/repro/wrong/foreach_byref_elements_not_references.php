<?php
// A by-ref foreach does not turn array elements into references: later reads, copies and the bound $v diverge from php.
// issue: #720
$a = [1, 2, 3];
foreach ($a as &$v) {}
foreach ($a as $v) {}
echo implode(',', $a), "\n";
$b = [1, 2, 3];
foreach ($b as &$w) { $w = $w * 2; }
$w = 99;
echo implode(',', $b), "\n";
$c = [1, 2, 3];
foreach ($c as &$x) {}
$d = $c;
$d[2] = 9;
echo $c[2], "\n";
$e = [1, 2];
foreach ($e as &$y) { $f = $e; $f[1] = 9; $y = 9; }
echo implode(',', $e), " ", implode(',', $f), "\n";
