<?php
// An int-returning function returning a float held in a mixed cell returns 0 instead of 2 (return-value twin of #721).
// issue: #743
function g(mixed $v): mixed { return $v; }
function ri(mixed $k): int { return g($k); }
var_dump(ri(2.0));
