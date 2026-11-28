<?php
// Native: a property of an erased receiver handed to a dynamic call whose target may take it by reference (#808): every class's typed slot is kept as a cell and its box is passed
final class Bx { public function __construct(public string $call) {} }
final class Un { public $call = 'un'; }
final class Ro { public function __construct(public readonly string $call) {} }
function keep(mixed &$x): void {}
function app(mixed &$x): void { $x .= '!'; }
function setInt(mixed &$x): void { $x = 42; }
function run(mixed $n, string $k, string $u): string { $k($n); return $u($n->call); }
$sel = fn(string $a) => $argc > 5 ? 'x' : $a;
echo run(new Bx('abc'), $sel('keep'), $sel('strtoupper')), "\n";
echo run(new Un(), $sel('keep'), $sel('strtoupper')), "\n";
echo run(new Ro('ro'), $sel('keep'), $sel('strtoupper')), "\n";
function w(mixed $o, string $f): void { $f($o->call); }
$b = new Bx('abc'); w($b, $sel('app')); echo $b->call, "\n";
$u = new Un(); w($u, $sel('app')); echo $u->call, "\n";
$u = new Un(); w($u, $sel('setInt')); var_dump($u->call);
$b = new Bx('abc'); w($b, $sel('setInt')); var_dump($b->call);
w($b, $sel('strlen')); echo "ok\n";
