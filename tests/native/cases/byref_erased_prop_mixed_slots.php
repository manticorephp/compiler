<?php
// A property name held in a cell slot by one class and a typed slot by another, through an erased receiver.
class A { public $s; public $a; public $i; }
class B { public string $s = "b"; public array $a = []; public int $i = 1; }
function same(string &$s): void { $s .= "!"; }
function add(array &$a): void { $a[] = "n"; }
function bump(int &$i): void { $i += 2; }
function f($o): void { $o->s = "v"; same($o->s); same($o->s); echo $o->s, "\n"; $o->a = ["x"]; add($o->a); echo implode(",", $o->a), "\n"; $o->i = 1; bump($o->i); echo $o->i, "\n"; }
f(new A); f(new B);
function loop($o, int $n): void { for ($i = 0; $i < $n; $i++) { $o->s = "v"; same($o->s); } }
$x = new A; $y = new B; loop($x, 1000); loop($y, 1000); $m0 = memory_get_peak_usage(); loop($x, 100000); loop($y, 100000);
echo (memory_get_peak_usage() - $m0) < 4000000 ? "flat\n" : "grows\n";
