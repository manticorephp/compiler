<?php
// Writing through a reference to a typed property named dynamically is lost.
// issue: #979
class A { public string $s = "a"; }
function f(A $o, string $n): void { $r = &$o->$n; $r = "x"; echo $o->s, "\n"; }
f(new A, 's');
