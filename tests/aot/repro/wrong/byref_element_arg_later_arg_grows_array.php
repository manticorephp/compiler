<?php
// A by-reference array element argument reads freed memory when a later argument grows the same array
// issue: #1181
function f(string &$x, mixed $y): void { echo $x, "\n"; $x .= "!"; }
function run(): void { $a = [str_repeat("q", 8)]; f($a[0], [$a[] = "1", $a[] = "2", $a[] = "3", $a[] = "4", $a[] = "5", $a[] = "6", $a[] = "7", $a[] = "8", $a[] = "9"]); echo $a[0], " ", count($a), "\n"; }
run();
