<?php
// Passing a property of an erased array element to an `array &` parameter segfaults.
// issue: #980
class O { public $t; }
class A { public $a; }
function add(array &$a): void { $a[] = "n"; }
function arr(array $xs): void { add($xs[1]->a); echo implode(",", $xs[1]->a), "\n"; }
$a = new A; $a->a = []; arr([new O, $a]);
