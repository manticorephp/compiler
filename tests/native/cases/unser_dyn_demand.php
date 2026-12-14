<?php
// stdlib demand: a run-time class name loads the SPL / DateTime preludes whole and unserialize allocates any of them
// (#936); run.sh compiles with NBE_ROUNDS=1, which takes no rounds hint and fails on a missed demand
final class C0 { public int $own = 1; }
$n = "C0";
echo serialize(unserialize(serialize(new $n()))), "\n";
$s = "stdClass";
var_dump(class_exists($s));
