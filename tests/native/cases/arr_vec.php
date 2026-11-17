<?php
// Packed arrays of int / float / string / bool: literal, read, write, append, count, COW, params, returns.
function total(array $a): int { $s = 0; for ($i = 0; $i < count($a); $i++) { $s += $a[$i]; } return $s; }
function fsum(array $a): float { $s = 0.0; for ($i = 0; $i < count($a); $i++) { $s += $a[$i]; } return $s; }
function make(int $n): array { $r = []; for ($i = 0; $i < $n; $i++) { $r[] = $i * $i; } return $r; }
function words(int $n): array { $r = []; for ($i = 0; $i < $n; $i++) { $r[] = "w" . $i; } return $r; }
function bump(array $a): array { $a[0] = $a[0] + 1000; return $a; }
function join2(array $a): string { $s = ""; for ($i = 0; $i < count($a); $i++) { $s = $s . $a[$i] . ";"; } return $s; }

$a = [1, 2, 3];
$a[] = 4;
$a[1] = 20;
echo $a[0], " ", $a[1], " ", $a[3], " ", count($a), " ", total($a), "\n";
$b = $a;
$b[0] = 99;
$b[] = 5;
echo $a[0], " ", $b[0], " ", count($a), " ", count($b), "\n";
$c = bump($a);
echo $a[0], " ", $c[0], "\n";
$m = make(10);
echo count($m), " ", $m[9], " ", total($m), "\n";
$f = [1.5, 2.25, -0.75];
$f[] = 10.0;
$f[0] = 0.5;
echo fsum($f), " ", $f[3], " ", count($f), "\n";
$s = ["x", "y"];
$s[] = "z" . count($a);
$s[0] = "first";
$t = $s;
$t[1] = "changed";
echo join2($s), " ", join2($t), "\n";
$w = words(5);
echo join2($w), " ", strlen($w[4]), "\n";
$bo = [true, false, true];
$bo[1] = true;
$n = 0;
for ($i = 0; $i < count($bo); $i++) { if ($bo[$i]) { $n++; } }
echo $n, "\n";
$e = [];
echo count($e), "\n";
$big = [];
for ($i = 0; $i < 1000; $i++) { $big[] = $i; }
for ($i = 0; $i < 1000; $i += 2) { $big[$i] = -$big[$i]; }
echo count($big), " ", total($big), " ", $big[999], " ", $big[998], "\n";
