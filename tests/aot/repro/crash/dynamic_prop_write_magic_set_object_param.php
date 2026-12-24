<?php
// Writing $o->$name through an `object`-typed parameter skips __set and crashes on a class that declares it.
// issue: #1099
class A { public function __set(string $n, mixed $v): void { echo "set $n\n"; } }
class B extends A {}
function w(object $o, string $p): void { $o->$p = 1; }
foreach (['x', 'y'] as $p) { w(new A, $p); w(new B, $p); }
echo "done\n";
