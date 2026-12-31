<?php
// Binding a ?array property to a reference held by a ?int property segfaults
// issue: #1190
class O { public ?int $n = null; public ?array $a = null; }
$o = new O;
$o->a = &$o->n;
var_dump($o->n, $o->a);
