<?php
// 3-class dispatch × 3e7 (class-id compare chain).
abstract class S { abstract public function f(int $x): int; }
final class A extends S { public function f(int $x): int { return $x + 1; } }
final class B extends S { public function f(int $x): int { return $x * 2; } }
final class C extends S { public function f(int $x): int { return $x - 3; } }
$a = new A(); $b = new B(); $c = new C();
$s = 0;
for ($i = 0; $i < 30000000; $i++) { $k = $i % 3; $r = $k === 0 ? $a : ($k === 1 ? $b : $c); $s = ($s + $r->f($i)) & 0xffffff; }
echo $s, "\n";
