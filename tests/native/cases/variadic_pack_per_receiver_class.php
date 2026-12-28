<?php
class A { public function m($x, ...$r) { return 'A' . json_encode([$x, $r]); } }
class B { public function m(...$r) { return 'B' . json_encode($r); } }
class C { public function m($x, $y = 5, $z = 6) { return 'C' . json_encode([$x, $y, $z]); } }
class D { public function m($x, $y, ...$r) { return 'D' . json_encode([$x, $y, $r]); } }
class E { public function __call($n, $a) { return 'E' . $n . json_encode($a); } }
class F { public function m(int ...$n) { return 'F' . array_sum($n); } }
abstract class P { abstract public function v(...$a); public function go() { return $this->v(1, 'b', [2]); } }
class P1 extends P { public function v(...$a) { return 'P1' . json_encode($a); } }
class P2 extends P { public function v($x = null, ...$a) { return 'P2' . json_encode([$x, $a]); } }
class Q { public A|B|C|D|null $t = null; public function run() { return $this->t->m('q', [1], 2.5); } }
function mk(int $i) { return match ($i) { 0 => new A, 1 => new B, 2 => new C, 3 => new D, 4 => new E }; }
for ($i = 0; $i < 5; $i++) { echo mk($i)->m('a', [1], 2.5), mk($i)->m('a', 'b'), "\n"; }
for ($i = 0; $i < 4; $i++) { $q = new Q; $q->t = mk($i); echo $q->run(), "\n"; }
$b = mk(1); echo $b->m(), $b->m(...[1, 2]), $b->m(0, ...['x', 'y']), "\n";
$f = [new F, new B][mk(0) instanceof A ? 0 : 1]; echo $f->m(1, 2, 3), "\n";
foreach ([new P1, new P2] as $p) { echo $p->go(), "\n"; }
$k = mk(0); if ($k instanceof A) { echo $k->m(1, 2, 3), $k->m('only'), "\n"; }
try { mk(3)->m('one'); } catch (ArgumentCountError $e) { echo get_class($e), "\n"; }
