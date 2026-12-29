<?php
class P {} class Q extends P {}
final class Inv { public function __invoke() { return 1; } }
function mm(mixed $x, mixed $t) { return $x instanceof $t ? "Y" : "n"; }
function mc(mixed $x, Closure $t) { return $x instanceof $t ? "Y" : "n"; }
function cm(Closure $x, mixed $t) { return $x instanceof $t ? "Y" : "n"; }
function cc(Closure $x, Closure $t) { return $x instanceof $t ? "Y" : "n"; }
function kk(callable $x, Closure $t) { return $x instanceof $t ? "Y" : "n"; }
function mp(mixed $x, P $t) { return $x instanceof $t ? "Y" : "n"; }
function oo(object $x, object $t) { return $x instanceof $t ? "Y" : "n"; }
function pc(P $x, Closure $t) { return $x instanceof $t ? "Y" : "n"; }
$n = 3;
$f = function () {};
$g = fn() => 1;
$h = function () use ($n) { return $n; };
$s = strlen(...);
$p = new P; $q = new Q; $inv = new Inv;
var_dump($f instanceof $g, $g instanceof $f, $f instanceof $f, $h instanceof $s, $s instanceof $h);
var_dump($f instanceof $p, $p instanceof $f, $inv instanceof $f, $f instanceof $inv);
var_dump($q instanceof $p, $p instanceof $q);
echo "mm ", mm($f, $g), mm($h, $s), mm($f, $p), mm($p, $f), mm($inv, $f), mm($f, $inv), mm($q, $p), mm($p, $q), mm(null, $f), mm(5, $f), mm('strlen', $f), mm([1], $f), mm(1.5, $f), "\n";
echo "mc ", mc($f, $g), mc($p, $g), mc($inv, $g), mc(null, $g), mc('strlen', $g), mc(5, $g), "\n";
echo "cm ", cm($f, $g), cm($f, $p), cm($f, 'Closure'), cm($f, 'P'), "\n";
echo "cc ", cc($f, $g), cc($h, $s), "\n";
echo "kk ", kk($f, $g), kk('strlen', $g), kk($inv, $g), "\n";
echo "mp ", mp($f, $p), mp($q, $p), "\n";
echo "oo ", oo($f, $g), oo($f, $p), oo($p, $f), oo($q, $p), "\n";
echo "pc ", pc($p, $g), "\n";
$list = [$f, $p, $h, 'x', null];
foreach ($list as $x) { echo $x instanceof $g ? "Y" : "n"; }
foreach ([$f, $p, $inv, 'Closure', '\Closure', 'closure', 'P'] as $t) { echo $f instanceof $t ? "Y" : "n"; }
echo "\n";
$name = 'Closure';
var_dump($f instanceof $name, $p instanceof $name);
function side() { echo "side\n"; return function () {}; }
var_dump($f instanceof (side()), $p instanceof (side()));
var_dump(!$f instanceof $g);

// a runtime name, any case
function id(mixed $v): mixed { return $v; }
$c = 'Closure'; $l = 'closure';
var_dump($f instanceof $c, $f instanceof $l, id($f) instanceof $l, $p instanceof $c);
var_dump(is_a($f, $c), is_subclass_of($f, $c));
var_dump(id([1, 2]) instanceof $f, id(5) instanceof $f, id(null) instanceof $f, id('Closure') instanceof $f);

// Closure cannot be instantiated: an Error, not a crash
try { new $c; echo "made\n"; } catch (\Error $e) { echo get_class($e), "\n"; }
