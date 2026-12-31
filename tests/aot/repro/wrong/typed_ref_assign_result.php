<?php
// The value of an assignment through a typed reference is not the coerced one (a string read as an int word)
// issue: #1189
class O { public int $n = 1; }
$o = new O;
$y = &$o->n;
$r = ($y = "7");
var_dump($r, $o->n);
