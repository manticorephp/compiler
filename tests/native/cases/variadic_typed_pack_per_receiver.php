<?php
class A { public function n(float ...$n) { var_dump($n); } }
class B { public function n($x, $y = 1) { var_dump($x, $y); } }
class C { public function n(string ...$n) { var_dump($n); } }
function m($i) { return [new A, new B, new C][$i]; }
m(0)->n(1, 2.5); m(1)->n(1, 2.5); m(2)->n(1, 2.5); m(0)->n(...[3, 4]);
