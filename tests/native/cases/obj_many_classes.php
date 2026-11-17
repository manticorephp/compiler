<?php
// More than four candidate classes: dispatch through the sorted {class id, fn} table and an
// indirect call; instanceof against a large id set; shared inherited bodies.
interface Op { public function apply(int $x): int; }
abstract class Named implements Op { public function tag(): string { return static::class; } }
final class Add1 extends Named { public function apply(int $x): int { return $x + 1; } }
final class Dbl extends Named { public function apply(int $x): int { return $x * 2; } }
final class Neg extends Named { public function apply(int $x): int { return -$x; } }
final class Sq extends Named { public function apply(int $x): int { return $x * $x; } }
class Mod7 extends Named { public function apply(int $x): int { return $x % 7; } }
final class Mod7b extends Mod7 {}
final class Id implements Op { public function apply(int $x): int { return $x; } }
final class Sub3 implements Op { public function __construct(public int $k = 3) {} public function apply(int $x): int { return $x - $this->k; } }

function run(Op $o, int $x): int { return $o->apply($o->apply($x)); }
function mk(int $i): Op
{
    if ($i === 0) { return new Add1(); }
    if ($i === 1) { return new Dbl(); }
    if ($i === 2) { return new Neg(); }
    if ($i === 3) { return new Sq(); }
    if ($i === 4) { return new Mod7(); }
    if ($i === 5) { return new Mod7b(); }
    if ($i === 6) { return new Id(); }
    return new Sub3();
}
function isNamed(Op $o): string { return $o instanceof Named ? "N" : "-"; }
function isMod(Op $o): string { return $o instanceof Mod7 ? "M" : "-"; }

$ops = 0;
$acc = 0;
for ($i = 0; $i < 8; $i++) {
    $o = mk($i);
    echo run($o, 5), isNamed($o), isMod($o), " ";
    $acc += run($o, $i);
}
echo "\n", $acc, "\n";
$t = 0;
$a = new Add1();
$m = new Mod7b();
for ($i = 0; $i < 100000; $i++) {
    $t += run($i % 2 === 0 ? $a : $m, $i);
}
echo $t, "\n";
