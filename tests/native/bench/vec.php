<?php
// vector class: 5e6 × (new, add, scale, dot); every step allocates.
final class V { public function __construct(public float $x, public float $y) {}
    public function add(V $o): V { return new V($this->x + $o->x, $this->y + $o->y); }
    public function scale(float $k): V { return new V($this->x * $k, $this->y * $k); }
    public function dot(V $o): float { return $this->x * $o->x + $this->y * $o->y; } }
function run(int $n): float { $s = 0.0; $a = new V(1.0, 2.0); for ($i = 0; $i < $n; $i++) { $b = new V((float)$i, 1.0); $s += $a->add($b)->scale(0.5)->dot($a); } return $s; }
echo run(5000000), "\n";
