<?php
// @nbe-check
interface Sh { public function f(string $s, int $n); }
final class A implements Sh { public function f(string $s, int $n): int { return strlen($s) + $n; } }
final class B implements Sh { public function f(string $s, int $n): string { return $s . $n; } }
function g(Sh $o, string $x): string { $r = $o->f(str_repeat($x, 2), strlen($x) - 1); return var_export($r, true); }
echo g(new A(), "ab"), " ", g(new B(), "cd"), "\n";
