<?php
// native: a call of a private method through an erased receiver raises the visibility Error where the class has __call (php calls __call).
// issue: #882
// @native
class A { private function hid(): string { return 'private'; } public function __call($n, $a) { return "__call($n)"; } }
class B { public function hid(): string { return 'public'; } }
function f(mixed $o): string { return $o->hid(); }
echo f(new A), "\n", f(new B), "\n";
