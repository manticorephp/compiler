<?php
// An int-returning function returning a float held in a mixed cell returns the coerced int (it returned 0; return-value twin of #721).
function g(mixed $v): mixed { return $v; }
function ri(mixed $k): int { return g($k); }
var_dump(ri(2.0));
