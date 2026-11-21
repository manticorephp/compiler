<?php
// Native backend: a by-ref parameter reached through a spread in a dynamic method call raises "must be passed by reference" instead of binding the element.
// issue: #781
// @native
class A { public function inc(&$x) { $x = $x + 1; return $x; } }
function dynamic(object $o, string $m, array &$args) { return $o->$m(...$args); }
$b = [10]; echo dynamic(new A, "inc", $b), " ", $b[0], "\n";
