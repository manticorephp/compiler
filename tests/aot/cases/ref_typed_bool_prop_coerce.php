<?php
// A store through a reference to a typed bool property takes the truth value (php weak mode), not the raw scalar.
class P { public bool $b = false; public $u = 1; }
function f(P $o): void { $r = &$o->b; $r = 5; var_dump($r, $o->b); $r = "0"; var_dump($o->b); $q = &$o->u; $o->u = "s"; var_dump($q); }
f(new P());
