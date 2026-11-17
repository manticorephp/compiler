<?php
// Converting an array to string (echo, concat, string param) prints "Array" instead of throwing TypeError (where php warns, we throw).
// issue: #726
function show(mixed $v): void {
    try { echo $v, "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
}
show([1, 2]);
show("ok");
try { $s = "x" . [1]; echo $s, "\n"; } catch (\TypeError $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
