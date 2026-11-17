<?php
function swapi(int &$a, int &$b): void { $t = $a; $a = $b; $b = $t; }
function swapf(float &$a, float &$b): void { $t = $a; $a = $b; $b = $t; }
function flip(bool &$b): void { $b = !$b; }
function inc(int &$x): void { $x++; }
function add3(int &$x): void { $x = $x + 3; }
function chain1(int &$x): void { chain2($x); }
function chain2(int &$x): void { chain3($x); }
function chain3(int &$x): void { $x = $x * 10; }
function both(int &$a, int &$b): void { $a = $a + 1; $b = $b + 1; }
function out(int &$r, int $v): void { $r = $v * 2; }
function scale(float &$f, float $k): void { $f *= $k; }

$i = 1; $j = 2; swapi($i, $j); echo $i, " ", $j, "\n";
$f = 1.5; $g = 2.25; swapf($f, $g); echo $f, " ", $g, "\n";
$b = true; flip($b); echo $b ? "t" : "f", "\n";
$n = 0;
for ($k = 0; $k < 1000000; $k++) { inc($n); }
echo $n, "\n";
$c = 2; chain1($c); echo $c, "\n";
$s = 5; both($s, $s); echo $s, "\n";
$o = 0; out($o, 21); echo $o, "\n";
$x = 4.0; scale($x, 0.5); scale($x, 3.0); echo $x, "\n";
function local(): int { $q = 7; add3($q); inc($q); return $q; }
echo local(), "\n";
