<?php
abstract class B0 { abstract function f($a); }
class X extends B0 { function f($a): int { return func_num_args(); } }
class Y extends B0 { function f($a): string { return implode(',', func_get_args()); } }
function run(B0 $b) { return $b->f(1, 2, 3); }
var_dump(run(new X), run(new Y));
