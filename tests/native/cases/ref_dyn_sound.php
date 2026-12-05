<?php
// A typed variable handed by reference to a dynamic call (a closure out of an array: the front end keeps the variable typed): a write the target makes before it throws is the variable's; a target that keeps the reference (captures it) aliases the variable afterwards.
$fs = [
    function (&$x) { $x = $x * 5; throw new RuntimeException('boom'); },
    function (&$x) { return function () use (&$x) { $x++; return $x; }; },
];
function run(array $fs, int $w): void
{
    $f = $fs[$w];
    $i = 3;
    try { $f($i); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
    var_dump($i);
    foreach ([4] as $v) {
        try { $f($v); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
        var_dump($v);
    }
    $h = $fs[$w + 1];
    $n = 10;
    $inc = $h($n);
    $inc();
    $inc();
    var_dump($n);
    $n = 20;
    var_dump($inc(), $n + 1);
}
run($fs, 0);
for ($k = 0; $k < 200000; $k++) {
    $h = $fs[$k % 1 + 1];
    $m = 7;
    $step = $h($m);
    $step();
    if ($m !== 8) { echo "bad\n"; }
}
echo "done\n";
