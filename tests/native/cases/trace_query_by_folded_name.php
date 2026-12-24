<?php
// The name of a trace query folded from string literals and literal constants: known before the program is linked.
use function debug_backtrace as bt;
const P = 'debug_';
class K { const GET = 'get'; const string BT = 'backtrace'; public static function run(): string { return names(self::GET . 'Trace', make()); } }
function show(array $t): string { $o = []; foreach ($t as $f) { $o[] = ($f['class'] ?? '') . ($f['type'] ?? '') . $f['function'] . ':' . ($f['line'] ?? '?'); } return implode(' ', $o); }
function via(string $f): string { return show($f()); }
function names(string $m, object $e): string { return show($e->$m()); }
function make(): Exception { return new Exception('x'); }
function aliased(): string { return show(bt()); }
echo via('debug_' . 'backtrace'), "\n";
echo via(P . 'backtrace'), "\n";
echo via(P . K::BT), "\n";
echo names("get" . "Trace", make()), "\n";
echo K::run(), "\n";
$f = 'debug_' . 'backtrace';
function outer(string $f): string { return via($f); }
echo outer($f), "\n";
echo aliased(), "\n";
