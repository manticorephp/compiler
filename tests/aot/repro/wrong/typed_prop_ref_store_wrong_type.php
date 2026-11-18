<?php
// A string written through a reference bound to a typed `int` property (`$r = &$o->v; $r = "x";`) is stored as a pointer instead of raising php's TypeError.
// issue: #760
class P
{
    public int $v = 1;
}
$o = new P;
$r = &$o->v;
try {
    $r = "x";
    echo "no error ", $o->v, "\n";
} catch (TypeError $e) {
    echo $e->getMessage(), "\n";
}
