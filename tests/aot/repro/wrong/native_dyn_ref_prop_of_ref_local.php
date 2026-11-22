<?php
// Native backend: a dynamic call handing a property of an object in a variable another dynamic call may take by reference is refused
// issue: #808
// @native
final class Bx { public function __construct(public string $call) {} }
function keep(mixed &$x): void {}
function run(mixed $n, string $k, string $u): string { $k($n); return $u($n->call); }
echo run(new Bx('abc'), $argc > 5 ? 'x' : 'keep', $argc > 5 ? 'y' : 'strtoupper'), "\n";
