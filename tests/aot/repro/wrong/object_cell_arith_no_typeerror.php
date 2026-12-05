<?php
// Adding an int to an object held in a mixed cell returns a pointer-derived int instead of throwing TypeError.
// issue: #723
function g(mixed $v) { try { return $v + 1; } catch (TypeError $e) { return $e->getMessage(); } }
var_dump(g(new stdClass));
