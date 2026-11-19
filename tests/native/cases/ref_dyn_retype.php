<?php
// A typed local handed to a dynamic call's by-ref target that writes another type: php retypes the variable; the front
// end typed it, so Manticore raises a TypeError naming the variable (an array / object local is tag-checked too).
$fs = [function (&$x) { $x = "s" . $x; }, function (&$x) { $x = $x * 2; }, function (&$x) { $x = 7; }];
function run(array $fs, int $w) {
    $f = $fs[$w];
    $i = 5;
    try { $f($i); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    var_dump($i);
    $a = [1, 2];
    try { $f($a); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    var_dump($a === [1, 2]);
}
run($fs, 1);
run($fs, 2);
$k = 3;
$h = $fs[count($fs) - 3];
try { $h($k); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($k);
