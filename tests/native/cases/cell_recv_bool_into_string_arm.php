<?php
// a bool at a string parameter of a cell receiver's other-class arm: php's '1' / '' coercion
class A { public function f(string $x): string { return 'A[' . $x . ']'; } }
class B { public function f(bool $x): string { return $x ? 'yes' : 'no'; } }
function call(bool $a, bool $v): string
{
    $o = $a ? new A() : new B();
    return $o->f($v);
}
echo call(true, true), call(true, false), call(false, true), call(false, false), "\n";
