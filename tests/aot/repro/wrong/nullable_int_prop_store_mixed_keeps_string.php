<?php
// A numeric string of unknown static type stored into a `?int` property stays a string.
// issue: #977
class O { public ?int $i = 1; }
function f(O $o, mixed $v): void { $o->i = $v; var_dump($o->i); }
f(new O, "11");
