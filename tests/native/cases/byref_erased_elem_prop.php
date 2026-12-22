<?php
// A property of an erased array element passed to a typed by-reference parameter.
class A { public $a; public $s; }
function add(array &$a): void { $a[] = "n"; }
function tail(string &$s): void { $s .= "!"; }
function arr(array $xs): void { add($xs[0]->a); tail($xs[0]->s); echo implode(",", $xs[0]->a), " ", $xs[0]->s, "\n"; }
$a = new A; $a->a = []; $a->s = "s"; arr([$a]);
