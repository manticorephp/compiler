<?php
// named arguments no parameter names are collected, string-keyed, by the variadic parameter
function g(mixed ...$args) { return json_encode($args); }
class K {
    public function m(mixed ...$args) { return json_encode($args); }
    public static function s(mixed ...$args) { return json_encode($args); }
    public function __construct(mixed ...$args) { echo json_encode($args), "\n"; }
}
function h(int $a, string ...$rest) { return $a . json_encode($rest); }
echo g(1, 2), g(b: 'bb'), g(1, x: 2), "\n";
$k = new K(message: 'm', context: []);
echo $k->m(message: 'm', ctx: [1]), K::s(a: 1), "\n";
echo h(1, p: 'x', q: 'y'), h(a: 5, z: 'zz'), "\n";
$f = 'g'; echo $f(1, k: 'v'), "\n";
$c = function (mixed ...$xs) { return json_encode($xs); };
echo $c(1, n: 2), "\n";
$args = ['u' => 1, 'v' => 2];
echo g(...$args), "\n";
