<?php
// @nbe-check
// Several classes with their own __call behind one cell call site share one argument array: values, a throw, a kept array.
class A { public function __call($n, $a) { return "A:$n:" . implode(',', $a); } }
class B { public array $kept = []; public function __call($n, $a) { $this->kept = $a; return count($a); } }
class C { public function __call($n, $a) { throw new RuntimeException("C:$n:" . $a[1]); } }
class D { public function go(int $x, string $s): string { return "D:$x$s"; } }
function site(mixed $o, int $x): mixed { return $o->go($x, str_repeat('s', $x)); }
$b = new B;
foreach ([new A, $b, new C, new D] as $o) {
    try { var_dump(site($o, 2)); } catch (RuntimeException $e) { echo $e->getMessage(), "\n"; }
}
var_dump($b->kept);
