<?php
// Allocation-heavy methods inlined, with refcount fast paths: values, destructor order, no leak.
final class V { public function __construct(public float $x, public float $y) {}
    public function add(V $o): V { return new V($this->x + $o->x, $this->y + $o->y); }
    public function scale(float $k): V { return new V($this->x * $k, $this->y * $k); }
    public function dot(V $o): float { return $this->x * $o->x + $this->y * $o->y; } }
final class D { public function __construct(public string $n) {} public function __destruct() { echo "d ", $this->n, "\n"; } }
function mk(string $n): D { return new D($n); }
function keep(D $d): string { return $d->n; }
function run(int $n): float { $s = 0.0; $a = new V(1.0, 2.0); for ($i = 0; $i < $n; $i++) { $b = new V((float)$i, 1.0); $s += $a->add($b)->scale(0.5)->dot($a); } return $s; }
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(300000), "\n";
echo ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat\n" : "LEAK\n";
$x = mk('a'); echo keep($x), "\n"; echo keep(mk('b')), "\n"; $x = mk('c'); echo "end\n";
