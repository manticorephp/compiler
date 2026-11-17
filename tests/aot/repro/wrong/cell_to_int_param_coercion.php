<?php
// A float or non-numeric string cell passed to an int parameter yields garbage instead of the coerced int or TypeError (twin of #721).
// issue: #742
function g(mixed $v): mixed { return $v; }
function fi(int $x) { return $x; }
foreach ([2.9, 1e30, "5 apples"] as $v) {
    try { var_dump(fi(g($v))); } catch (TypeError $e) { echo explode(", called", $e->getMessage())[0], "\n"; }
}
