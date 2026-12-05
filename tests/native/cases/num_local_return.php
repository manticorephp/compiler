<?php
// @nbe-openssl
// int|float locals returned: kept unboxed through the loop, boxed at the return
function acc(int $n) { $s = 0; for ($i = 0; $i < $n; $i++) { $s += $i / ($i % 7 + 1) + ($i * 3) / 2; } return $s; }
function big(int $n) { $s = 0; for ($i = 1; $i <= $n; $i++) { $s = $s * 3 + $i / 1; } return $s; }
function exact(int $a, int $b) { $q = $a / $b; if ($q > 10) { return $q; } $q = $q * 2; return $q; }
function negz() { $z = 0; $z = $z / -1; $z = -$z; return $z; }
$f = function (int $n) { $t = 0; for ($i = 1; $i <= $n; $i++) { $t += 10 / $i; } return $t; };
var_dump(acc(1000), acc(7), acc(0), big(30), big(45), exact(100, 4), exact(7, 2), exact(9, 3), negz(), $f(5));
$m0 = memory_get_usage();
for ($k = 0; $k < 20000; $k++) { $x = big(40); }
var_dump($x, memory_get_usage() - $m0 < 100000 ? 'flat' : 'leak');
