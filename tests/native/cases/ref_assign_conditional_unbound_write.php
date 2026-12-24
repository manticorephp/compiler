<?php
// A write after a `=&` that did not run lands in the local's own value: branches, loops, static, generators, properties.
function f(bool $b): void { $a = [1]; if ($b) { $x = &$a[0]; } $x = 2; echo $a[0], " ", $x, "\n"; }
f(false); f(true);
function g(int $k): void { $a = [1]; $s = "q"; if ($k == 1) { $x = &$a[0]; } elseif ($k == 2) { $x = &$s; } else {} $x = 7; echo $a[0], $s, $x, "\n"; }
g(0); g(1); g(2);
class O { public $p = 1; public int $q = 4; }
function h(bool $b): void { $o = new O; if ($b) { $z = &$o->p; $w = &$o->q; } $z = 3; $w = 9; echo $o->p, $o->q, $z, $w, "\n"; }
h(false); h(true);
function gen(bool $b) { $a = [1]; if ($b) { $x = &$a[0]; } $x = 2; yield $a[0]; yield $x; }
foreach ([false, true] as $b) foreach (gen($b) as $v) echo $v; echo "\n";
function st(bool $b) { static $x = 5; $a = [1]; if ($b) { $x = &$a[0]; } echo $x, " "; $x++; echo $x, " ", $a[0], "\n"; }
st(false); st(true); st(false);
function lp(int $n): void { $a = [1,2,3]; for ($i = 0; $i < $n; $i++) { $x = 0; $x = &$a[$i]; $x += 10; } echo implode(",", $a), "\n"; }
lp(0); lp(3);
$m = [1]; if (count($m) > 5) { $t = &$m[0]; } $t = 8; echo $m[0], $t, "\n";
