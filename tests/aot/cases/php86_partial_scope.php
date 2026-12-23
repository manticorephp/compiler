<?php
// PHP 8.6 partial application: the callee's scope for defaults, known receivers, builtin signatures

class A
{
    const R = 1;
    const S = 'a';
    private const P = 'private';
    public static function f($x, $fl = self::R | 4) { return "$x:$fl"; }
    public static function g($x, $y = self::P, $z = [self::S]) { return "$x:$y:" . $z[0]; }
    public function j($x, $s = self::S) { return "$x$s"; }
    public function m($a, $d = -1) { return "A$d"; }
    public function st() { return static::who(?); }
    public function who($a) { return "A$a"; }
}
class B extends A
{
    const R = 2;
    const S = 'b';
    public function m($a, $d = -2) { return "B$d"; }
    public function who($a) { return "B$a"; }
}
class Caller
{
    const R = 3;
    public static function go() { return A::f(?, ...)(1); }
}
function viaBase(A $o) { return $o->m(?, ...); }

echo Caller::go(), " ", A::f(?, ...)(1), "\n";
echo A::g(?, ...)('x'), "\n";
echo (new B)->j(?, ...)(1), "\n";
echo viaBase(new B)(1), " ", viaBase(new A)(1), "\n";
echo (new B)->st()(1), " ", (new A)->st()(1), "\n";

interface I { function go($a, $b); }
interface J { function other(); }
interface K extends J, I {}
abstract class Q implements I { public function run() { return $this->go(b: ?, a: 4)(9); } }
class Q2 extends Q { public function go($a, $b) { return "$a-$b"; } }
function viaK(K $k) { return $k->go(b: 2, a: ?); }
class K2 implements K { public function go($a, $b) { return "$a/$b"; } public function other() {} }
class L { public function put(array &$a, $v) { $a[] = $v; } }
class H
{
    private L $l;
    public function __construct() { $this->l = new L; }
    public function run() { $x = []; $f = $this->l->put($x, ?); $f(1); return count($x); }
}
echo (new Q2)->run(), " ", viaK(new K2)(1), " ", (new H)->run(), "\n";

echo strpos('banana', ...)('n'), " ", str_repeat(times: 3, string: ?)('ab'), " ", strtoupper(?)('q'), "\n";
echo ord(?)('A'), chr(?)(66), " ", intdiv(?, 2)(9), " ", get_debug_type(?)(1.5), " ", gettype(...)([]), "\n";
var_dump(is_null(?)(null), is_string(?)('s'), floatval(?)('1.5'));

function i($x, int $n = null) { return $x . ($n ?? 'null'); }
foreach ((new ReflectionFunction(i(?, ?)))->getParameters() as $p) { $t = $p->getType(); echo $t === null ? "-" : $t, "|"; }
echo "\n", i(?, ...)(3, 7), "\n";
