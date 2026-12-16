<?php
// cell_mcall_mega — a method call on a cell receiver (`mixed`) cycling through eight classes at one site
// (megamorphic: past the four entries of a site's inline cache), plus a two-class site, a protected call from
// the base class's scope and a call with a defaulted argument. docs/design/native/name-tables.md.
abstract class Op
{
    abstract public function ap(int $k): int;
    protected function tw(int $k): int { return $k * 2; }
    public function viaBase(mixed $o, int $k): int { return $o->tw($k); }
}
final class O1 extends Op { public function ap(int $k, int $d = 1): int { return $k + $d; } }
final class O2 extends Op { public function ap(int $k, int $d = 2): int { return $k + $d; } }
final class O3 extends Op { public function ap(int $k, int $d = 3): int { return $k + $d; } }
final class O4 extends Op { public function ap(int $k, int $d = 4): int { return $k + $d; } }
final class O5 extends Op { public function ap(int $k, int $d = 5): int { return $k + $d; } protected function tw(int $k): int { return $k * 3; } }
final class O6 extends Op { public function ap(int $k, int $d = 6): int { return $k ^ $d; } }
final class O7 extends Op { public function ap(int $k, int $d = 7): int { return $k - $d; } }
final class O8 extends Op { public function ap(int $k, int $d = 8): int { return $k | $d; } }

/** @param array<int, mixed> $ops */
function mega(array $ops, int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $o = $ops[$i & 7]; $s += $o->ap($i); } return $s; }
/** @param array<int, mixed> $ops */
function two(array $ops, int $n): int { $s = 0; for ($i = 0; $i < $n; $i++) { $o = $ops[$i & 1]; $s += $o->ap($i, 3); } return $s; }
/** @param array<int, mixed> $ops */
function prot(array $ops, int $n): int { $b = $ops[0]; $s = 0; for ($i = 0; $i < $n; $i++) { $s += $b->viaBase($ops[$i & 7], $i); } return $s; }

$ops = [new O1(), new O2(), new O3(), new O4(), new O5(), new O6(), new O7(), new O8()];
$n = 4000000 * max(1, $argc);
echo mega($ops, $n), "\n", two($ops, $n), "\n", prot($ops, $n >> 1), "\n";
