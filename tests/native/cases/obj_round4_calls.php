<?php
// @nbe-openssl
// round 4: func_get_args through dispatch / cell receivers / reflection / __call, dispatch over differing defaults
abstract class B0 { abstract function f($a); }
class X extends B0 { function f($a) { return func_get_args(); } }
class Y extends B0 { function f($a) { return [count(func_get_args()), func_num_args()]; } }
function run(B0 $b) { return $b->f(1, 2, 3); }
var_dump(run(new X), run(new Y));
class M { function __call($n, $a) { return $this->real(...$a); } function real() { return func_get_args(); } }
var_dump((new M)->foo(1, 2));
class R { function m($a) { return func_get_args(); } }
var_dump((new ReflectionMethod('R', 'm'))->invoke(new R, 1, 2, 3));
function ff($a) { return func_get_args(); }
var_dump((new ReflectionFunction('ff'))->invoke(1, 2));
function noret($x) { echo "got $x\n"; }
var_dump((new ReflectionFunction('noret'))->invoke(5));
var_dump((new ReflectionFunction('noret'))->invokeArgs([7]));
abstract class Base { abstract function open(string $mode = 'r', int $n = 1): string; }
class A extends Base { function open(string $mode = 'r', int $n = 1): string { return "A:$mode:$n"; } }
class B extends Base { function open(string $mode = 'w', int $n = 2): string { return "B:$mode:$n"; } }
class C extends Base { function open(string $mode = 'r', int $n = 3): string { return "C:$mode:$n"; } }
class D extends Base { function open(string $mode = "d", int $n = 4): string { return "D:$mode:$n"; } }
class E extends Base { function open(string $mode = "e", int $n = 5): string { return "E:$mode:$n"; } }
class F extends A {}
function goo(Base $b) { return $b->open() . ' ' . $b->open('x') . ' ' . $b->open('y', 9); }
foreach ([new A, new B, new C, new D, new E, new F] as $o) echo goo($o), "\n";
class P0 { function f($a) { return "P0:$a"; } }
class P1 extends P0 { function f($a) { return "P1:" . implode(',', func_get_args()); } }
function side($v) { echo "side $v\n"; return $v; }
function h(P0 $p) { return $p->f(side(1), side(2), side(3)); }
echo h(new P0), "\n", h(new P1), "\n";
class CA { public function find() { return 'A:' . implode(',', func_get_args()); } }
class CB { public function find($name) { return "B:$name"; } }
function viaCell($f) { $x = 'q'; $r = $f->find($x = side('v'), side('w')); return $r . '/' . $x; }
echo viaCell(new CA), ' ', viaCell(new CB), "\n";
enum S: string { case A = 'a'; }
enum P { case X; }
function tt(mixed $v) { var_dump($v instanceof BackedEnum, $v instanceof UnitEnum, $v instanceof S); }
tt(S::A); tt(P::X); tt(new R);
