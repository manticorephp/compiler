<?php
// var_dump marks an array element that is a shared reference with `&` (not one whose reference is the only holder),
// and a closure's by-ref captures.
$a = [1, "s", [2]];
$r = &$a[0];
$t = &$a[2];
var_dump($a);
unset($r);
var_dump($a);
$x = 5;
$y = "v";
$f = function () use (&$x, $y) { return $x; };
var_dump($f);
$n = ["k" => &$x, "j" => $x];
var_dump($n);
print_r($n);
echo "\n";
