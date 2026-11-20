<?php
// @nbe-openssl
// A reflection trampoline's `return C::d()` of a static method that returns nothing answers null (the native floor
// for an `unknown` call to a no-value function, as for a plain function call).
class C {
    public static function d() {}
    public static function e(int $x) { if ($x > 0) { echo "e$x\n"; } }
}
var_dump((new ReflectionMethod('C', 'd'))->invoke(null));
var_dump((new ReflectionMethod('C', 'e'))->invoke(null, 2));
