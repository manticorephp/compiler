<?php
function f() { $a = ['x' => 'a', 'y' => 'b']; $r = &$a['x']; var_dump($a); $b = ['a', 'b', 'c']; unset($b[0]); $q = &$b[1]; var_dump($b); }
f();
class A { public array $l = ['a', 'b']; public $u = ['a', 'b']; }
function g() { $a = new A; $r = &$a->l[0]; $q = &$a->u[0]; var_dump($a); var_dump($a->l); unset($a->l[1]); var_dump($a->l); var_dump($a); }
g();
