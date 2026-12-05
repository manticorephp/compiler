<?php
// a method called through a receiver that may be either of two classes, one taking `int` and one `string`: the string
// argument coerces (or raises php's TypeError) in the int arm instead of refusing the function
class A { public function f(int $x): string { return 'A' . ($x + 1); } }
class B { public function f(string $x): string { return 'B' . $x; } }
function call(bool $a, string $s): string
{
    $o = $a ? new A() : new B();
    $t = $s . '';
    return $o->f($t);
}
echo call(false, 'abc'), "\n";
echo call(true, '41'), "\n";
try {
    echo call(true, 'abc'), "\n";
} catch (TypeError $e) {
    echo get_class($e), "\n";
}
