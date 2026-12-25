<?php
// A trace asked for only through a string literal that names the method: the call stack is recorded all the same.
class Deep { public function make(): Exception { return new Exception('x'); } }
function names(array $trace): string { $o = []; foreach ($trace as $f) { $o[] = ($f['class'] ?? '') . ($f['type'] ?? '') . $f['function'] . ':' . ($f['line'] ?? '?'); } return implode(' ', $o); }
function build(): Exception { return (new Deep())->make(); }
function viaMethod(object $o, string $m): string { return names($o->$m()); }
echo viaMethod(build(), 'getTrace'), "\n";
$c = [build(), 'getTrace'];
echo names($c()), "\n";
