<?php
function push(array &$a, int $v): void { $a[] = $v; }
function inc(int &$x): void { $x++; }
function ap(string &$s): void { $s .= "!"; }
function reset_(array &$a): void { $a = [9, 9]; }
function addrow(array &$m): void { $m[] = [1, 2]; $m[0][] = 7; }
function grow(array &$row): void { $row[] = 5; }
function show(array $a): void { foreach ($a as $v) { echo $v, " "; } echo "\n"; }
$a = [-1];
for ($i = 0; $i < 1000; $i++) { push($a, $i); }
echo count($a), " ", $a[999], "\n";
$x = [1, 2, 3]; $y = $x; push($x, 4); echo count($y), " ", count($x), "\n";
$c = [10, 20, 30]; inc($c[1]); show($c);
$d = $c; inc($d[0]); show($c); show($d);
$n = [[1, 2], [3, 4]]; inc($n[1][0]); echo $n[1][0], "\n";
$nn = $n; grow($nn[0]); echo count($n[0]), " ", count($nn[0]), "\n";
$r = [1]; reset_($r); show($r);
$g = [[0]]; addrow($g); echo count($g), " ", count($g[0]), "\n";
$s = ["a" => 1, "b" => 2]; inc($s["b"]); echo $s["b"], "\n";
$w = ["x", "y"]; ap($w[1]); echo implode(",", $w), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $t = [$i]; push($t, 1); reset_($t); inc($t[0]); $u = ["s" . $i]; ap($u[0]); }
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
