<?php
// Unary minus on a string or object held in a mixed cell returns garbage instead of throwing TypeError.
// issue: #741
function g(mixed $v): mixed { return $v; }
foreach (["abc", new stdClass] as $v) {
    $a = g($v);
    try { var_dump(-$a); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
