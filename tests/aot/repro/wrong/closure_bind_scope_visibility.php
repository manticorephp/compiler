<?php
// A closure bound with Closure::bind($f, null, A::class) reads a private property of an unrelated class instead of throwing.
// issue: #881
class A { private $a = 'a'; }
class B { private $p = 'privateOfB'; }
$f = function ($o, $n) { return $o->$n; };
$bound = Closure::bind($f, null, A::class);
try { echo $bound(new B, 'p'), "\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
$g = function ($o) { return $o->p; };
$b2 = Closure::bind($g, null, A::class);
try { echo $b2(new B), "\n"; } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
