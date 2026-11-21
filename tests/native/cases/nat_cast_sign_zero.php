<?php
// (float) of a string keeps the sign of a zero; an array casts to 0 / 1, not its count.
function f(mixed $x): float { return (float)$x; }
function i(mixed $x): int { return (int)$x; }
var_dump(f("-0"), f("0"), f(" -0 "), f("0x1A"), f("-0.0"), f("-7"));
var_dump(i([1, 2, 3]), i([]), f([4, 5]), f([]));
var_dump(unserialize(serialize(-0.0)), serialize(unserialize('d:-0;')));
