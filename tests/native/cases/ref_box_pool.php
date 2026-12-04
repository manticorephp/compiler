<?php
// Ref boxes come off a free list: many short-lived references (more than the list holds), reuse after release,
// references surviving next to freed ones, a typed property reference, a by-ref array element.
function bump(int &$n): void { $n++; }
function keep(array &$a, string $k, string $v): void { $a[$k] = $v; }
$sum = 0;
for ($i = 0; $i < 20000; $i++) {
    $x = $i;
    bump($x);
    $arr = [$i, $i + 1];
    foreach ($arr as &$e) { $e *= 2; }
    unset($e);
    $sum += $x + $arr[0] + $arr[1];
}
echo $sum, "\n";
$held = [];
for ($i = 0; $i < 6000; $i++) {
    $v = "s$i";
    $held[] = &$v;
    unset($v);
}
echo count($held), ' ', $held[0], ' ', $held[5999], "\n";
$held = null;
$m = [];
for ($i = 0; $i < 5000; $i++) { keep($m, "k" . ($i % 7), "v$i"); }
echo implode(',', $m), "\n";
$fns = [];
for ($i = 0; $i < 3000; $i++) {
    $c = 0;
    $fns[] = function () use (&$c, $i) { $c += $i; return $c; };
}
$t = 0;
foreach ($fns as $f) { $t += $f() + $f(); }
echo $t, "\n";
class T { public int $n = 1; }
$o = new T();
$r = &$o->n;
$r = 41;
$r++;
echo $o->n, "\n";
try { $r = "x"; } catch (TypeError $e) { echo get_class($e), "\n"; }
unset($r);
$o->n = 5;
echo $o->n, "\n";
