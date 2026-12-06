<?php
// A callable-typed parameter accepts an object without __invoke: php throws TypeError at the call, Manticore raises Error at first use.
// issue: #894
class Plain {}
function apply(callable $f, int $x): mixed { return $f($x); }
try { apply(new Plain, 1); } catch (TypeError $e) { echo get_class($e), "\n"; }
