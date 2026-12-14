<?php
interface Cfg {}
class RealCfg implements Cfg {}
interface I { public function f(string $s); }
class A implements I { public function f(string $s) { if ($s === 'n') { return null; } return new RealCfg; } }
class B implements I { public function f(string $s) { $r = new \ReflectionClass(RealCfg::class); if ($s === 'n') { return null; } return $r->newInstance(); } }
class C implements I { private ?Cfg $c = null; public function f(string $s): ?Cfg { return $this->c; } }
class D implements I { public function f(string $s): int|false { return false; } }
function run(I $x): void {
    $d = $x->f('n');
    echo get_class($x), ' ', gettype($d), ' ', var_export(null !== $c = $x->f('n'), true), "\n";
}
foreach ([new A, new B, new C, new D] as $x) { run($x); }
