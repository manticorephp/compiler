<?php
// Dynamic and fixed-name property reads over a class family: subclasses that redeclare a slot share one arm,
// a private shadow, an uninitialized typed slot, __get and an extra slot keep their own.
abstract class Base { public int $n = 1; public int $w = 0; protected string $p = 'base'; }
final class A extends Base { public int $w = 3; }
final class B extends Base { public int $w = 2; public int $h = 5; }
final class C extends Base { public int $w = 7; }
final class D extends Base { public int $w = 4; private string $q = 'dq'; public function q(string $k): string { return $this->$k; } }
final class E extends Base { public int $w = 9; public int $u; }
final class M extends Base { public function __get(string $k): mixed { return 'magic:' . $k; } }

function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }

$objs = [new A(), new B(), new C(), new D(), new E(), new M()];
$sum = 0;
$reads = [['n', [0, 1, 2, 3, 4, 5]], ['w', [0, 1, 2, 3, 4, 5]], ['h', [1, 5]], ['u', [4, 5]], ['p', [5]], ['zz', [5]]];
foreach ($reads as [$raw, $which]) {
    $k = name($raw, $argc);
    foreach ($which as $i) {
        $o = $objs[$i];
        try {
            $v = $o->$k;
            echo get_class($o), '->', $k, ' = ', var_export($v, true), "\n";
            if (is_int($v)) {
                $sum += $v;
            }
        } catch (Error $e) {
            echo get_class($o), '->', $k, ' ! ', $e->getMessage(), "\n";
        }
    }
}
for ($r = 0; $r < 3; $r++) {
    foreach ($objs as $o) {
        $k = name($r === 0 ? 'w' : 'n', $argc);
        $sum += $o->$k;
    }
}
echo (new D())->q(name('q', $argc)), "\n";
/** @param Base[] $os */
function fixed(array $os): int { $s = 0; foreach ($os as $o) { $s += $o->w; } return $s; }
echo fixed($objs), ' ', $sum, "\n";
$e = new E();
$e->u = 11;
$k = name('u', $argc);
echo $e->$k, "\n";
