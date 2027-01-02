<?php
// `++` / `--` of a float through a reference, as a statement and as a value.
function f(float &$v): float { $v++; $a = $v++; $b = --$v; $v--; return $a * 100 + $b; }
function s(): float { static $n = 0.25; return ++$n; }
function g(): void { global $gx; $gx--; echo $gx--, "\n"; }
$x = 1.5;
echo f($x), " ", $x, "\n";
echo s(), " ", s(), "\n";
$gx = 9.5;
g();
echo $gx, "\n";
$c = function () use (&$x): void { $x++; };
$c();
echo $x, "\n";
