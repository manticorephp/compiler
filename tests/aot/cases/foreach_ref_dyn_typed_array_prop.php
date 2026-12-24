<?php
// A by-reference foreach over a typed array property named dynamically leaves garbage in it.
class A { public array $list = ['a', 'b']; }
function f(A $o, string $n): void { foreach ($o->$n as &$v) { $v .= "!"; } unset($v); echo implode(",", $o->$n), "\n"; }
f(new A, 'list');
