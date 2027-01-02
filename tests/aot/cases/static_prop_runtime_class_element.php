<?php
class A { public static array $l = []; }
function f(string $c) { $c::$l[] = 1; $c::$l["k"] = 2; echo json_encode($c::$l), isset($c::$l["k"]); unset($c::$l["k"]); echo count($c::$l), "\n"; }
f("A");
