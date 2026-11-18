<?php
// Closure::bind / bindTo / call: a copy of the closure with a new $this (captures co-owned), the late-bound $this of a
// top-level closure, an arrow fn capturing beside $this; 200k rebinds stay flat.
final class A
{
    public function __construct(private int $v = 1) {}
    public function get(): Closure { return function () { return $this->v; }; }
    public function adder(): Closure { return function (int $k) { return $this->v + $k; }; }
}
final class B { public function __construct(private int $v) {} }
$a = new A();
$f = $a->get();
echo $f(), "\n";
$a2 = new A(2);
$g = Closure::bind(function () { return $this->v * 10; }, new B(5), B::class);
echo $g(), "\n";
$h = $f->bindTo($a2);
echo $h(), " ", $f(), "\n";
echo $a->adder()->call(new A(7), 3), "\n";
$s = "cap";
$c2 = Closure::bind(fn() => $s . $this->v, new B(9), B::class);
echo $c2(), "\n";
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += $f->bindTo(new A($i))();
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = "t" . $i;
    $n += $f->bindTo(new A($i % 7))() + strlen(Closure::bind(fn() => $t . $this->v, new B($i), B::class)());
    $n += $a->adder()->call(new A(1), $i % 3);
}
echo $n, "\n";
echo memory_get_peak_usage() - $before < 2000000 ? "flat\n" : "leak\n";
