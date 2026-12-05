<?php
// A closure that captures a `global` / `static` slot by reference and stores another kind into it.
function g1(): void
{
    global $g;
    $h = function () use (&$g): void { $g = "x"; };
    $h();
}
$g = 5;
g1();
echo $g, "\n";
function s1(): void
{
    static $s = 5;
    $h = function () use (&$s): void { $s = "x"; };
    $h();
    echo $s, "\n";
    $k = function () use (&$s): void { $s .= "y"; };
    $k();
    echo $s, "\n";
}
s1();
function g2(): void
{
    global $q;
    $k = function () use (&$q): void { $q .= "y"; };
    $k();
}
$q = "a";
g2();
echo $q, "\n";
