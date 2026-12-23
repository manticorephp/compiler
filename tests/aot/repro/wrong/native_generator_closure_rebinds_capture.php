<?php
// The native backend refuses a generator closure that rebinds its capture with `=&`.
// issue: #1039
// @native
$x = 1;
$g = function () use ($x) { $a = [5, 6]; $x = &$a[1]; $x++; yield $a[1]; yield $x; };
foreach ($g() as $v) { echo $v, "\n"; }
