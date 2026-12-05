<?php
// A void method in a tested `C::$m()` dispatch, an enum out of a virtual call whose other target returns an int,
// a nested unset on an erased-element array that creates nothing.
enum E: int { case A = 1; case B = 7; }
class K {
    public static function yes(int $x): bool { return $x > 1; }
    public static function nop(int $x): void { echo "nop $x\n"; }
}
foreach (['yes', 'nop', 'yes'] as $m) { echo K::$m(2) ? "T" : "F", "\n"; }
abstract class B { abstract protected function t(int $i); public function same($want): bool { return $this->t(1) === $want; } public function get() { return $this->t(1); } }
final class EB extends B { protected function t(int $i): E { return $i === 1 ? E::B : E::A; } }
final class IB extends B { protected function t(int $i) { return 7; } }
$e = new EB; $i = new IB;
var_dump($e->same(E::B), $e->same(7), $i->same(7), $i->same(E::B), $e->get(), $i->get());
function erased(): array { return json_decode('{"x":{"y":1,"z":2},"w":3}', true); }
$f = function () { $a = erased(); unset($a['x']['y']); unset($a['q']['r']); echo json_encode($a), "\n"; $b = []; unset($b['x']['y']); echo count($b), "\n"; unset($a["w"]["v"]); };
try { $f(); } catch (Error $x) { echo get_class($x), ": ", $x->getMessage(), "\n"; }
