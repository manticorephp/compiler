<?php
class A { static function who(string $x) { return static::class.$x; } static function f(array $a) { return forward_static_call_array([self::class, "who"], $a) . forward_static_call_array([A::class,"who"], ["l"]). forward_static_call([A::class,"who"], "d"); } }
class B extends A {}
echo B::f(["g"]), "\n";
