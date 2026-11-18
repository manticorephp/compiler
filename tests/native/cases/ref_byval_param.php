<?php
/** @param int[] $a */
function dblAll(array $a): int { foreach ($a as &$v) { $v *= 2; } return array_sum($a); }
function inc(int &$n): void { $n++; }
/** @param int[] $a */
function bumpFirst(array $a): array { inc($a[0]); return $a; }
/** @param int[] $a */
function pushIt(array $a): array { $f = function (array &$x): void { $x[] = 9; }; return $a; }
$o = [1, 2, 3];
echo dblAll($o), " ", implode(",", $o), "\n";
echo implode(",", bumpFirst($o)), " ", implode(",", $o), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $o = [$i, 2]; $r = dblAll($o); $q = bumpFirst($o); }
echo $r, " ", $q[0], "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
