<?php
// Comparing a cyclic object graph raises php's nesting Error; a long acyclic chain compares; uninitialized typed
// properties on both sides compare equal.
final class N { public ?N $next = null; public function __construct(public int $v) {} }
function chain(int $n, int $last): N { $h = new N($last); for ($i = 0; $i < $n; $i++) { $x = new N(0); $x->next = $h; $h = $x; } return $h; }
var_dump(chain(70, 1) == chain(70, 1), chain(70, 1) == chain(70, 2));
$c1 = new N(1); $c1->next = $c1;
$c2 = new N(1); $c2->next = $c2;
try { var_dump($c1 == $c2); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
var_dump($c1 == $c1, new N(3) == new N(3));
final class D { public int $v = 1; }
final class U { public D $d; public string $s; public int $n = 0; }
var_dump(new U == new U);
$u1 = new U; $u1->s = 'a'; $u2 = new U; $u2->s = 'a'; $u3 = new U;
var_dump($u1 == $u2, $u1 == $u3);
