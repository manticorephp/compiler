<?php
// an erased receiver beside a class with __call: the variadic is still packed
class Bag { public $items = []; public function push(...$values) { foreach ($values as $v) $this->items[] = $v; return $this; } }
class Stack { public $s = []; public function push($value) { $this->s[] = $value; return $this; } }
class Magic { public function __call($n, $a) { return "$n:" . count($a); } }
function erase($x) { return $x; }
function label($s) { return "L:$s"; }
$all = [new Bag, new Stack, new Magic];
$b = erase($all[0]);
$b->push(['url' => null, 'label' => label('a')])->push(['url' => 'n', 'label' => label('b')], 2);
echo json_encode($b->items), "\n";
echo erase($all[2])->push(1, 2), "\n";
