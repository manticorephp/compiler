<?php
// constant() does not resolve "self::X", nor a private trait constant read from the using class.
// issue: #1162
trait T { private const Z = "z"; static function t() { echo constant(self::class . '::Z'), "\n"; } }
class U { use T; }
class A { private const Y = "y"; static function s() { echo constant('self::Y'), "\n"; } }
try { U::t(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
try { A::s(); } catch (Error $e) { echo $e->getMessage(), "\n"; }
