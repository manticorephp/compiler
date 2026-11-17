<?php
// `/` and `%` on a string, array or object held in a mixed cell return a number instead of throwing TypeError (siblings of #723).
// issue: #739
function g(mixed $v): mixed { return $v; }
foreach (["x", [1], new stdClass] as $v) {
    $a = g($v);
    try { var_dump($a / 2); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { var_dump($a % 2); } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
}
