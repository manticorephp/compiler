<?php
// `readonly` or `private(set)` alone on a constructor parameter promotes a public property.
class C { function __construct(readonly int $x = 3, private(set) int $y = 4) {} }
$c = new C;
var_dump($c->x, $c->y);
var_dump($c);
