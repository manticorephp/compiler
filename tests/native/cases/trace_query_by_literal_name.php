<?php
// A trace asked for only through a string literal that names the query: the call stack is recorded all the same.
class Deep { public function make(): Exception { return new Exception('x'); } }
function names(array $trace): string { $o = []; foreach ($trace as $f) { $o[] = ($f['class'] ?? '') . ($f['type'] ?? '') . $f['function'] . ':' . ($f['line'] ?? '?'); } return implode(' ', $o); }
function build(): Exception { return (new Deep())->make(); }
function viaString(string $f): string { return names($f()); }
function outer(string $f): string { return viaString($f); }
function viaMap(array $map): string { return names($map['bt']()); }
function viaMethod(object $o, string $m): string { return names($o->$m()); }
echo outer('debug_backtrace'), "\n";
echo viaMap(['bt' => 'debug_backtrace']), "\n";
echo viaMethod(build(), 'getTrace'), "\n";
$c = [build(), 'getTrace'];
echo names($c()), "\n";
