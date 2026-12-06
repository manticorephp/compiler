<?php
interface I { public function go(); }
class A implements I { public function go() { } }
class B implements I { public function go() { return 5; } }
function t(I $i) { var_dump($i->go()); }
t(new A()); t(new B());
$o = new A();
var_dump($o->go());
