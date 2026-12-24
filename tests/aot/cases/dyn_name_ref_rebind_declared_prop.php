<?php
// `=&` onto a property (static or dynamic name, erased receiver) rebinds the slot; it never writes through the old reference.
class P { public $a; public $b; }
class S { public $x; public $y;
    public function go(string $n, array &$r): void { $this->$n = &$r[1]; $this->$n = &$r[2]; $this->$n = 'z'; echo $r[1], ' ', $r[2], ' ', $this->y, "\n"; } }

$refs = [1 => 'one', 2 => 'two'];
$p = new P;
$n = 'b';
$p->$n = &$refs[2];
echo $p->b, "\n";
$p->$n = &$refs[1];
echo $p->b, "\n";
echo $refs[2], "\n";

// an erased receiver, static and dynamic name: rebind, then write through the new binding only
function byDyn($o, string $n): void { $x = 'one'; $y = 'two'; $o->$n = &$x; echo $o->$n, "\n"; $o->$n = &$y; echo $o->$n, "\n"; $o->$n = 'w'; echo "$x $y\n"; }
function byName($o): void { $x = 'one'; $y = 'two'; $o->b = &$x; echo $o->b, "\n"; $o->b = &$y; echo $o->b, "\n"; $o->b = 'w'; echo "$x $y\n"; }
byDyn(new P, 'b');
byName(new P);

// elements of a by-ref array parameter, through an erased receiver
function elems($o, $n, array &$r): void { $o->$n = &$r[1]; $o->$n = &$r[2]; $o->$n = 'w'; echo $r[1], $r[2], "\n"; $o->b = &$r[1]; $o->b = &$r[2]; $o->b = 'u'; echo $r[1], $r[2], "\n"; }
$er = [1 => 'one', 2 => 'two']; elems(new P, 'b', $er);

// conditional and sibling-branch rebinds
function branch(int $k): void { $o = new P; $n = 'a'; $x = 'x'; $y = 'y'; if ($k > 0) { $o->$n = &$x; } if ($k > 1) { $o->$n = &$y; } else { $o->$n = 'v'; } echo "$x $y ", $o->a, "\n"; }
branch(0); branch(1); branch(2);

// static, global and generator-local sources
function statics(): void { static $s = 's'; global $g; $g = 'g'; $o = new P; $n = 'b'; $o->$n = &$s; $o->$n = &$g; $o->$n = 'G'; echo "$s $g\n"; }
statics();
function gen(): Generator { $o = new P; $n = 'b'; $x = 'one'; $y = 'two'; $o->$n = &$x; yield $o->b; $o->$n = &$y; yield $o->b; $o->$n = 'w'; yield "$x $y"; }
foreach (gen() as $v) { echo $v, "\n"; }

$s = new S; $r = [1 => 'one', 2 => 'two']; $s->go('y', $r);


$std = new stdClass; $v = 'v'; $w = 'w'; $k = 'k'; $std->$k = &$v; $std->$k = &$w; $std->$k = 'q'; echo "$v $w\n";

// by-ref write-backs and relocated buffers over a reference slot keep the binding
function mod(array &$x): void {}
function add(array &$x): void { $x[] = "added"; }
function bump(int &$i): void { $i += 2; }
function tail(string &$s): void { $s .= "!"; }
function wbTyped(P $o): void {
    $x = [str_repeat("q", 8), str_repeat("r", 8)]; $o->a = &$x;
    for ($i = 0; $i < 3; $i++) { mod($o->a); $j = [str_repeat("j", 8), str_repeat("k", 8)]; }
    echo implode(",", $x), " | ", implode(",", $o->a), "\n";
    for ($i = 0; $i < 20; $i++) { array_push($o->a, str_repeat("p", 8)); mod($o->a); add($o->a); }
    sort($o->a); array_shift($o->a); array_unshift($o->a, "first"); array_pop($o->a);
    echo count($x), " ", count($o->a), " ", $x[0], " ", $o->a[1], "\n";
    $n = 1; $o->b = &$n; bump($o->b); bump($o->b); echo "$n {$o->b}\n";
    $t = str_repeat("s", 8); $o->b = &$t; tail($o->b); tail($o->b); echo "$t {$o->b}\n";
}
wbTyped(new P);

// each rebind gives the previous box back
$o = new P; $n = 'b';
$start = memory_get_peak_usage();
for ($i = 0; $i < 100000; $i++) {
    $arr = [str_repeat('k', 64), str_repeat('l', 64)];
    $o->$n = &$arr[0];
    $o->$n = &$arr[1];
}
echo memory_get_peak_usage() - $start < 4 * 1024 * 1024 ? "flat\n" : "leak\n";
