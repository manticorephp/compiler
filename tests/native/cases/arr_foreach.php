<?php
// foreach over packed arrays: value, key => value, break / continue, nested loops, a body that writes its subject.
function squares(int $n): array { $r = []; for ($i = 0; $i < $n; $i++) { $r[] = $i * $i; } return $r; }
function firstOver(array $a, int $lim): int { foreach ($a as $v) { if ($v > $lim) { return $v; } } return -1; }
function firstWord(array $w, string $p): string { foreach ($w as $s) { if (strlen($s) > 3) { return $s . $p; } } return "none"; }
function grow(array $a): array { foreach ($a as $v) { $a[] = $v * 10; } return $a; }

$a = [10, 20, 30, 40, 50];
$s = 0;
foreach ($a as $v) { $s += $v; }
echo $s, "\n";
foreach ($a as $k => $v) { echo $k, ":", $v, " "; }
echo "\n";
foreach ($a as $v) { if ($v === 20) { continue; } if ($v === 40) { break; } echo $v, " "; }
echo "\n";
foreach (squares(6) as $i => $q) { echo $i, "=", $q, ","; }
echo "\n";
echo firstOver($a, 25), " ", firstOver($a, 99), "\n";
$t = 0;
foreach ($a as $x) { foreach ($a as $y) { if ($y > $x) { break; } $t += $x * $y; } }
echo $t, "\n";
$b = $a;
foreach ($b as $k => $v) { $b[$k] = $v + 1; $b[] = $v; }
echo count($b), " ", $b[0], " ", $b[4], " ", $b[9], "\n";
$g = grow([1, 2, 3]);
echo count($g), " ", $g[3], " ", $g[5], "\n";
$words = ["ab", "hello", "xy", "world"];
echo firstWord($words, "!"), " ", firstWord(["a"], "?"), "\n";
$out = "";
foreach ($words as $i => $w) { $out = $out . $i . $w; }
echo $out, "\n";
$f = [0.5, 1.25, 2.0];
$fs = 0.0;
foreach ($f as $fv) { $fs += $fv * 2; }
echo $fs, "\n";
$m = [[1, 2], [3, 4, 5], []];
foreach ($m as $row) { $c = 0; foreach ($row as $v) { $c += $v; } echo count($row), "/", $c, " "; }
echo "\n";
$u = [1, 2, 3, 4, 5, 6];
foreach ($u as $k => $v) { if ($v % 2 === 0) { unset($u[$k]); } }
echo count($u), ":";
foreach ($u as $k => $v) { echo " ", $k, "=", $v; }
echo "\n";
$u[] = 7;
foreach ($u as $k => $v) { echo $k, "=", $v, " "; }
echo "\n";
