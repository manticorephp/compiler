<?php
// The only trace query is a method name folded from string literals and a constant.
class K { const GET = 'get'; }
function names(object $e, string $m): string { $o = []; foreach ($e->$m() as $f) { $o[] = $f['function'] . ':' . ($f['line'] ?? '?'); } return implode(' ', $o); }
function make(): Exception { return new Exception('x'); }
echo names(make(), 'get' . 'Trace'), "\n";
echo names(make(), K::GET . "Trace"), "\n";
