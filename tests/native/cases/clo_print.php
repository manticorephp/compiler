<?php
// var_dump / print_r / var_export of a Closure as php 8.4+ prints it: name ({closure:where:line}), file, line,
// static (by-value captures of every kind), this, parameter (by-ref / optional / variadic).
namespace N;

function f()
{
    return fn($a = 1, ...$r) => 1;
}
final class C
{
    public int $v = 7;
    public static function s()
    {
        return static function (int &$x) {
            return function () {};
        };
    }
    public function m(bool $b, float $x)
    {
        $arr = [1, "two"];
        return function (string $s) use ($b, $x, $arr) { return $this->v; };
    }
}
$o = f();
print_r($o);
echo "\n";
$p = C::s();
var_dump($p);
$q = 1;
var_dump($p($q));
$k = 3;
$s = "x";
var_dump(function () use ($k, $s) { return $k; });
var_dump((new C())->m(true, 1.5));
print_r([(new C())->m(false, 0.25)]);
echo "\n";
var_export(fn() => 1);
echo "\n";
var_export([fn() => 1]);
echo "\n";
