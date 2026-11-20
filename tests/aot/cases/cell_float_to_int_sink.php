<?php
// An untyped value (a cell) holding an integral float reaches an int parameter, property or return as that int (php's coercive mode).
class P { public int $n = 0; }
function f(int $x): int { return $x + 1; }
function g($c) { return f($c); }
function r($c): int { return $c; }
$v = 2.0;
var_dump(f($v));
var_dump(g(2.0));
var_dump(g(-6.0));
var_dump(g(3));
$a = [1, 2.0, "4", 1.0e15];
foreach ($a as $e) { var_dump(f($e)); }
$m = rand(0, 0) ? "x" : 5.0;
var_dump(f($m));
$p = new P();
foreach ($a as $e) { $p->n = $e; var_dump($p->n); }
var_dump(r(7.0), r(8));
foreach ([NAN, 1.0e20] as $bad) {
    try { g($bad); } catch (TypeError $e) { echo get_class($e), "\n"; }
}
