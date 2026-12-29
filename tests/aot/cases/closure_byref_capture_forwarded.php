<?php
// a by-ref capture handed on by reference through a nested closure
$fib = (function () use (&$fib) { return function ($n) use (&$fib) { return $n < 2 ? $n : $fib($n - 1) + $fib($n - 2); }; })(); echo $fib(10), "\n";

$x = 1; $f = (function () use (&$x) { return function () use (&$x) { return ++$x; }; })(); echo $f(), $f(), $x, "\n";
$g = (function () use (&$zn2) { return function () use (&$zn2) { return $zn2 === null ? "n" : $zn2; }; })(); echo $g(); $zn2 = "s"; echo $g(), "\n";
function r() { $f = function () use (&$f) { return function ($n) use (&$f) { return $n; }; }; return $f; } echo r()()(4), "\n";
$f = null; $f = (function () use (&$f) { return function ($n) use (&$f) { return $n < 1 ? 0 : 1 + $f($n - 1); }; })(); echo $f(4), "\n";
