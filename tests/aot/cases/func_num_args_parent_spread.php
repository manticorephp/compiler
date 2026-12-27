<?php
class Base { public function f($a, $b = null, $c = null) { return func_num_args(); } }
class El extends Base {
    public function f($a, $b = null, $c = null) { return parent::f(...func_get_args()); }
    public function g(array $x) { return parent::f(...$x); }
    public function h($x) { return parent::f($x); }
    public function i(array $x) { return $this->f(...$x); }
}
$e = new El;
echo $e->f(1), $e->f(1, 2), " ", $e->g([1]), $e->g([1, 2]), " ", $e->h(1), " ", $e->i([1]), $e->i([1,2]), " ", (new Base)->f(...[1]), "\n";
// surplus past the parameters, through the same parent:: spread
class P { public function f($a) { return implode(',', func_get_args()) . ':' . func_num_args(); } }
class C extends P { public function f($a) { return parent::f(...func_get_args()); } }
echo (new C)->f(1), " ", (new C)->f(1, 2, 3), "\n";
