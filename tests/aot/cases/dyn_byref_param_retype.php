<?php
// A by-value parameter handed to a dynamic by-ref target that writes another type: php retypes the parameter.
$fs = [function (&$x) { $x = strlen($x) * 10; }, function ($x) { return $x; }];
function apply(mixed $f, string $v): void
{
    $f($v);
    var_dump($v);
}
function applyInt(mixed $f, int $n, float $d): void
{
    $f($n);
    $f($d);
    var_dump($n, $d);
}
apply($fs[0], "abc");
apply($fs[1], "abc");
applyInt($fs[0], 12345, 1.5);
function sfx(&$s) { $s = [$s]; }
function named(string $n, int $i): void { $n($i); var_dump($i); }
named('sfx', 4);
