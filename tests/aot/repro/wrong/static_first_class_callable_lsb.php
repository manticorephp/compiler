<?php
// `static::m(...)` binds the declaring class, so the override in the called class is not run.
// issue: #1160
class A { static function m() { return "A"; } static function get() { return static::m(...); } }
class B extends A { static function m() { return "B"; } }
echo B::get()(), "\n";
echo A::get()(), "\n";
