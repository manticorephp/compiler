<?php
// static:: inside a closure binds the declaring class instead of the called one
// issue: #1017
class A { public static function s() { return static::class; }
  public static function w() { return fn() => static::s(); } }
class B extends A {}
echo B::w()(), "\n";
