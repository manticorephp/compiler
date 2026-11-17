<?php
// Small callees inlined into loops: getters, a leaf chain, a callee whose param is reassigned, one used twice.
final class P { public function __construct(public int $x, public int $y) {}
    public function x(): int { return $this->x; }
    public function y(): int { return $this->y; }
    public function sum(): int { return $this->x() + $this->y(); } }
function sq(int $a): int { return $a * $a; }
function clampi(int $v, int $lo, int $hi): int { if ($v < $lo) { $v = $lo; } elseif ($v > $hi) { $v = $hi; } return $v; }
function twice(int $a): int { return sq($a) + sq($a + 1); }
function fl(float $a, float $b): float { return $a * 0.5 + $b; }
$p = new P(3, 4);
$t = 0;
for ($i = 0; $i < 100000; $i++) { $t += $p->sum() + clampi($i - 50000, -7, 9) + twice($i & 15); }
echo $t, "\n";
$f = 0.0;
for ($i = 0; $i < 1000; $i++) { $f = fl($f, 1.25); }
echo $f, "\n";
echo clampi(PHP_INT_MAX, 0, 5), clampi(PHP_INT_MIN, -1, 5), clampi(3, 0, 5), "\n";
