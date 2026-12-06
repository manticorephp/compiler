<?php
// by-ref closure captures: use (&$x) of locals, globals, statics, params; outliving the frame; rebinding; recursion
function counter(): Closure
{
    $n = 0;
    return function () use (&$n) { return ++$n; };
}
$c = counter();
$c(); $c();
echo "counter ", $c(), "\n";
$d = counter();
echo "fresh ", $d(), " old ", $c(), "\n";

function strs(): void
{
    $s = "a";
    $app = function (string $t) use (&$s) { $s .= $t; };
    $app("b");
    $app("c");
    echo "str $s\n";
    $s = "x";
    $app("y");
    echo "str $s\n";
}
strs();

function arrs(): array
{
    $a = [1];
    $push = function (int $v) use (&$a): void { $a[] = $v; };
    $push(2);
    $push(3);
    $b = $a;
    $push(4);
    echo "arr ", implode(",", $a), " copy ", implode(",", $b), "\n";
    return $a;
}
echo "ret ", implode(",", arrs()), "\n";

$g = 5;
function viaGlobal(): int
{
    global $g;
    $f = function () use (&$g) { $g *= 2; };
    $f();
    $f();
    return $g;
}
echo "global ", viaGlobal(), " ", $g, "\n";

function viaStatic(): int
{
    static $s = 1;
    $f = function () use (&$s) { $s += 10; };
    $f();
    return $s;
}
viaStatic();
echo "static ", viaStatic(), "\n";

function viaParam(int &$p): Closure
{
    return function () use (&$p) { $p++; };
}
$v = 7;
$inc = viaParam($v);
$inc();
$inc();
echo "param $v\n";

$m = 1;
$f1 = function () use (&$m) { $m++; };
$f2 = function () use (&$m) { $m *= 10; };
$f1(); $f2(); $f1();
echo "shared $m\n";

$outer = 0;
$mk = function () use (&$outer) {
    return function () use (&$outer) { $outer += 100; };
};
$inner = $mk();
$inner();
echo "nested $outer\n";

$fib = function (int $n) use (&$fib): int { return $n < 2 ? $n : $fib($n - 1) + $fib($n - 2); };
echo "fib ", $fib(15), "\n";

class Box
{
    public int $k = 3;
    public function adder(int &$v): Closure
    {
        return function () use (&$v) { $v += $this->k; };
    }
}
$val = 1;
$add = (new Box())->adder($val);
$other = new Box();
$other->k = 10;
$b1 = $add->bindTo($other);
$b1();
$add();
echo "bind $val\n";

$x = "keep";
$hold = function () use (&$x) { return $x; };
unset($x);
echo "unset ", $hold(), "\n";

$cnt = 0;
for ($i = 0; $i < 200000; $i++) {
    $s = "s" . $i;
    $w = function () use (&$s, &$cnt) { $s .= "!"; $cnt++; };
    $w();
}
echo "loop $cnt $s\n";
$base = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $arr = [$i];
    $w = function () use (&$arr) { $arr[] = 1; };
    $w();
}
echo memory_get_peak_usage() - $base < 1000000 ? "flat\n" : "grows\n";
