<?php
// `$o->$name` name first: one slot every class has at one offset reads with no class test; a name only some classes
// declare tests the class and sends the others to their miss (__get / undefined); a site over more than six names
// goes through its inline cache first (literal names fill it; a built name, a magic, private or uninitialized read
// never does; five classes cycle four entries). Visibility errors, `__get` for an inaccessible name, `??`.
abstract class Shape { public int $n = 1; public int $w = 0; public $tag = 'shape'; }
final class Sq extends Shape { public int $w = 3; }
final class Re extends Shape { public int $w = 2; public int $h = 5; }
final class Ci extends Shape { public int $w = 7; protected int $r = 9; }
final class Tr extends Shape { public int $w = 4; private string $s = 'tri'; public function get(string $k): mixed { return $this->$k; } }
final class Mg extends Shape { public int $w = 6; private int $hid = 1; public function __get(string $k): mixed { return 'magic:' . $k; } }
final class Un extends Shape { public int $w = 8; public int $late; }

final class Wide { public int $a = 1; public int $b = 2; public $c = 'c'; public int $d = 4; public int $e = 5; public $f = [6]; public int $g = 7; public int $big = PHP_INT_MAX; }
final class Wide2 { public int $g = 70; public int $a = 10; public $c = 'c2'; public int $b = 20; public int $d = 40; public int $e = 50; public $f = 60; }
final class Wide3 { public $a = 'w3'; public int $b = 200; public int $c = 300; public int $d = 400; public int $e = 500; public int $f = 600; public int $g = 700; }
final class Wide4 { public int $a = 1000; public int $b = 2000; public int $c = 3000; public int $d = 4000; public int $e = 5000; public int $f = 6000; public int $g = 7000; }
final class Wide5 { public int $g = -7; public int $f = -6; public int $e = -5; public int $d = -4; public int $c = -3; public int $b = -2; public int $a = -1; }

abstract class Pt { public int $x = 1; public int $y = 2; }
final class P2 extends Pt { public int $y = 20; }
final class P3 extends Pt { public int $z = 300; }
final class P4 extends Pt { public int $x = 4000; }

function name(string $s, int $argc): string { return $argc > 0 ? $s : ''; }
function show(mixed $v): string { return is_array($v) ? 'array(' . count($v) . ')' : var_export($v, true); }
/** @param Shape[] $os */
function sum(array $os, string $p, int $reps): int { $s = 0; for ($i = 0; $i < $reps; $i++) { $s += $os[$i % count($os)]->$p; } return $s; }
/** @param Pt[] $ps */
function psum(array $ps, string $p, int $reps): int { $s = 0; for ($i = 0; $i < $reps; $i++) { $s += $ps[$i & 3]->$p; } return $s; }
function rdm(mixed $o, string $p): string
{
    try {
        return show($o->$p);
    } catch (Error $e) {
        return '! ' . $e->getMessage();
    }
}
function rd(object $o, string $p): string
{
    try {
        return get_class($o) . '->' . $p . ' = ' . show($o->$p);
    } catch (Error $e) {
        return get_class($o) . '->' . $p . ' ! ' . $e->getMessage();
    }
}

$pts = [new P2(), new P3(), new P4(), new P3()];
echo psum($pts, name('x', $argc), 400), ' ', psum($pts, name('y', $argc), 400), ' ', psum([new P3(), new P3(), new P3(), new P3()], name('z', $argc), 4), "\n";
foreach ($pts as $o) {
    echo rd($o, name('z', $argc)), "\n";
}
$shapes = [new Sq(), new Re(), new Ci(), new Tr(), new Mg(), new Un()];
echo sum($shapes, name('n', $argc), 600), ' ', sum($shapes, name('w', $argc), 600), "\n";
foreach (['n', 'w', 'tag', 'h', 'r', 's', 'hid', 'late', 'zz'] as $p) {
    foreach ($shapes as $o) {
        echo rd($o, name($p, $argc)), "\n";
    }
}
$ci = new Ci();
$sq = new Sq();
echo (new Tr())->get(name('s', $argc)), ' ', $ci->{name('r', $argc)} ?? 'quiet', ' ', $sq->{name('zz', $argc)} ?? 'quiet', "\n";
$u = new Un();
$u->late = 12;
echo rd($u, name('late', $argc)), ' ', rd($u, name('l' . str_repeat('a', $argc) . 'te', $argc)), "\n";

$wide = [new Wide(), new Wide2(), new Wide3(), new Wide4(), new Wide5()];
$out = [];
for ($r = 0; $r < 3; $r++) {
    foreach (['a', 'b', 'c', 'd', 'e', 'f', 'g'] as $p) {
        $k = name($p, $argc);
        foreach ($wide as $o) {
            $out[] = show($o->$k);
        }
    }
}
echo implode(' ', $out), "\n";
$k = name('bi', $argc) . name('g', $argc);
for ($r = 0; $r < 3; $r++) {
    echo rd($wide[0], $k), ' ', rd($wide[1], $k), ' ', rd($wide[0], name('big', $argc)), "\n";
}
echo rdm(name('str', $argc), name('a', $argc)), ' ', rdm(41 + $argc, name('b', $argc)), "\n";
