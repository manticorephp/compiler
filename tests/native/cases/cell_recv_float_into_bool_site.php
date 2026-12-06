<?php
// a method read at a bool site through a receiver whose other class answers a float / int: php's truthiness
class A { public function ok(): bool { return true; } }
class B { public function ok(): float { return 0.0; } }
class C { public function ok(): int { return 5; } }
function t(object $o): string { return $o->ok() ? 'T' : 'F'; }
echo t(new A()), t(new B()), t(new C()), "\n";
