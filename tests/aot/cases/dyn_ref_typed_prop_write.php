<?php
// A dynamic call whose target takes its argument by reference writes back into a typed property and into any property of an erased receiver.
final class Bx { public function __construct(public string $call) {} }
final class Un { public $call = 'un'; }
function app(mixed &$x): void { $x .= '!'; }
$sel = fn(string $a) => $argc > 5 ? 'x' : $a;
function wt(Bx $o, string $f): void { $f($o->call); }
function wm(mixed $o, string $f): void { $f($o->call); }
$b = new Bx('abc'); wt($b, $sel('app')); echo $b->call, "\n";
$u = new Un(); wm($u, $sel('app')); echo $u->call, "\n";
$b = new Bx('abc'); wm($b, $sel('app')); echo $b->call, "\n";
