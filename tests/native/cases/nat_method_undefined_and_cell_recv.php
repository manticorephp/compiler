<?php
// A method no class of the receiver has raises php's Error (arguments not evaluated); a method call on an erased
// (cell) receiver used as a value; a function whose every return calls a throw-only / void function.
final class Envelope { public function __construct(public string $tag) {} }
class C { public ?Closure $f = null; public function twice(int $x): int { return 2 * $x; } }
function id($x) { return $x; }
function mark(string $s): string { echo "arg $s\n"; return $s; }
try {
    $e = new Envelope('z');
    echo $e->alsoMissing(mark('one')), "\n";
} catch (Error $err) {
    echo get_class($err), ': ', $err->getMessage(), "\n";
}
$o = new C;
$o->f = fn() => 7;
$g = id($o)->f;
echo $g->__invoke(), "\n";
echo id($o)->twice(21), "\n";
class B { public static function t() { throw new RuntimeException("boom"); } public static function v() { echo "v\n"; } }
class A { public function m() { return B::t(); } public static function s() { return (new A)->m(); } }
function chain() { return A::s(); }
function quiet() { return B::v(); }
try { chain(); } catch (Exception $x) { echo get_class($x), ' ', $x->getMessage(), ' ', count($x->getTrace()), "\n"; echo strlen((string)$x) > 0 ? "str\n" : "empty\n"; }
var_dump(quiet());
