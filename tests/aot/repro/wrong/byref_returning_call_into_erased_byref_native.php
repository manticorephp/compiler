<?php
// A by-reference returning function's result passed to a by-reference parameter of an erased callable is not written through
// issue: #990
function &gr(): int { static $x = 1; return $x; }
function g(mixed $f): void
{
    try { $f(gr()); } catch (Error $e) { echo get_class($e), "\n"; }
    echo gr(), "\n";
}
g(function (&$v) { $v = 2; });
