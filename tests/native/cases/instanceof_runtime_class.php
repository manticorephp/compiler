<?php
// `$x instanceof $t` / is_a / is_subclass_of with a run-time class (a name or an object) over the registry
// @nbe-openssl
interface I {}
class D implements I { public $v; }
class E extends D {}
class F {}
function t(mixed $x, mixed $t) { return $x instanceof $t ? 'Y' : 'n'; }
function w(mixed $x, string $t) { return is_a($x, $t) ? 'Y' : 'n'; }
$d = new D;
$e = new E;
$f = new F;
echo t($d, $d), t($e, $d), t($d, $e), t($f, $d), t(null, $d), t(5, $d), t($e, 'D'), t($f, 'D'), t($e, 'I'), t($e, '\\I'), t($e, 'nope'), "\n";
echo w($e, 'D'), w($f, 'D'), w($e, 'I'), w($d, 'E'), w('E', 'D'), "\n";
$names = ['D', 'E', 'I'];
foreach ($names as $n) {
    echo $n, ':', is_subclass_of($e, $n) ? 'Y' : 'n', is_subclass_of('E', $n) ? 'Y' : 'n', is_a('E', $n, true) ? 'Y' : 'n', "\n";
}
try {
    $bad = 5;
    var_dump($d instanceof $bad);
} catch (Error $x) {
    echo get_class($x), ': ', $x->getMessage(), "\n";
}
