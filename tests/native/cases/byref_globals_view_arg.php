<?php
// A global also reached through $GLOBALS holds its value boxed: passed by reference it is a cell slot.
function inc(int &$x) { $x++; }
function app(array &$a) { $a[] = 2; }
function any(mixed &$v) { $v .= "v"; }
function str(string &$v) { $v .= "s"; }
$n = 5; inc($n); echo $n, "\n"; echo $GLOBALS["n"], "\n";
$arr = [1]; app($arr); echo implode(",", $arr), implode(",", $GLOBALS["arr"]), "\n";
$m = "m"; any($m); echo $m, $GLOBALS["m"], "\n";
$s = "t"; str($s); echo $s, $GLOBALS["s"], "\n";
function f() { global $n; inc($n); echo $n, $GLOBALS["n"], "\n"; }
f();
function fl(float &$x) { $x += 0.5; }
class K { static function bump(int &$x) { $x++; } function m(int &$x) { $x++; } }
$d = 1.5; fl($d); echo $d, $GLOBALS["d"], "\n";
K::bump($n); $k = new K; $k->m($n); echo $n, $GLOBALS["n"], "\n";
$z = [3, 1]; sort($z); echo implode(",", $GLOBALS["z"]), "\n";
preg_match('/a/', 'xa', $mm); echo $mm[0], $GLOBALS["mm"][0], "\n";
