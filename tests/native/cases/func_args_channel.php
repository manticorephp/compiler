<?php
// func_get_args / func_num_args / func_get_arg through the call-site channel: surplus arguments past the parameter
// list, omitted defaults, methods, static methods, constructors, nested calls in the arguments.
function f($a, $b = 2) { return [func_num_args(), func_get_args()]; }
function g() { return func_get_args(); }
function h(int $x) { return func_num_args() . ':' . func_get_arg(func_num_args() - 1); }
class K {
    public array $got;
    public function __construct($p = 'd') { $this->got = func_get_args(); }
    public function m($x = null) { return func_num_args(); }
    public static function s(...$rest) { return count(func_get_args()); }
    public static function t($a) { return func_get_args(); }
}
var_dump(f(1), f(1, 5), f(1, 5, 'x', [9]));
var_dump(g(), g(3, 'y'));
echo h(4), ' ', h(4, 'z'), "\n";
$k = new K();
var_dump($k->got, (new K('a', 'b'))->got);
echo $k->m(), $k->m(1), $k->m(1, 2, 3), ' ', K::s(1, 2, 3), "\n";
var_dump(K::t(1, f(7, 8, 9), 'w'));
echo count(g(...[1, 2, 3])), "\n";
$fcc = $k->m(...); echo $fcc(), $fcc(1, 2), "
";
