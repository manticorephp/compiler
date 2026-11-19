<?php
// A body that ends without `return` gives null to a cell caller (an untyped closure is typed cell: its dynamic call
// used to hand back a stale word), and a `?C` value holding null boxes to the null cell (var_dump, a mixed parameter).
final class A {}
function f(int $x): ?A { return $x > 0 ? new A() : null; }
function m(mixed $v): string { return gettype($v); }
var_dump(f(0));
var_dump(f(1));
echo m(f(0)), " ", m(f(2)), "\n";
$c = function () { echo "v\n"; };
var_dump($c());
function call(callable $cb): mixed { return $cb(); }
var_dump(call(function () { echo "z\n"; }));
final class H {
    public $cb;
    public array $a = [];
    public function run(): mixed { $cb = $this->cb; $a = $this->a; return $cb(...$a); }
}
$h = new H();
$h->cb = function ($x = 1) { return $x + 1; };
var_dump($h->run());
$h->cb = function () { };
var_dump($h->run());
$h->a = [5];
$h->cb = function (int $x) { if ($x > 9) { return $x; } };
var_dump($h->run());
