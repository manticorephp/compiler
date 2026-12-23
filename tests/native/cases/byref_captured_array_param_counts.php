<?php
// An array param mutated in the body and captured by reference leaves the caller's array alive and unchanged.
function g(array $a) { $a[] = 2; $f = function () use (&$a) { $a[] = 3; }; $f(); return implode(",", $a); }
function w(array $a) { $f = function () use (&$a) { $a[0] = 5; }; $f(); return implode(",", $a); }
function r(array $a) { $f = function () use (&$a) { return implode(",", $a); }; return $f(); }
$l = [str_repeat("q", 40)];
$n = [1, 2];
for ($i = 0; $i < 3; $i++) {
    echo g($l), " ", w($n), " ", r($l), "\n";
    $k = [str_repeat("w", 40)];
    echo $l[0], " ", $n[0], " ", $k[0], "\n";
}
function spin(int $c) { for ($i = 0; $i < $c; $i++) { g([str_repeat("z", 4000)]); w([str_repeat("z", 4000)]); r([str_repeat("z", 4000)]); } }
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
