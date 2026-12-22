<?php
// A property of an erased array element passed by reference binds the property, in every class holding it as a cell.
class O { public $t; }
class A { public $a; }
function add(array &$a): void { $a[] = "n"; }
function str(string &$s): void { $s .= "s"; }
function num(int &$i): void { $i += 10; }
function any(mixed &$v): void { $v .= "v"; }
function thr(array &$a): void { $a[] = "t"; throw new Exception("x"); }
function arr(array $xs): void {
  add($xs[1]->a); add($xs[1]->a); echo implode(",", $xs[1]->a), "\n";
  $xs[1]->a = "x"; str($xs[1]->a); any($xs[1]->a); echo $xs[1]->a, "\n";
  $xs[1]->a = 1; num($xs[1]->a); echo $xs[1]->a, "\n";
  $xs[1]->a = []; try { thr($xs[1]->a); } catch (Exception $e) {} echo implode(",", $xs[1]->a), "\n";
}
$a = new A; $a->a = []; arr([new O, $a]);
