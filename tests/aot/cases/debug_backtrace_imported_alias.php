<?php
// `use function debug_backtrace as bt`: the call through the alias is the only trace query.
use function debug_backtrace as bt;
function f(): string { $o = []; foreach (bt() as $x) { $o[] = $x['function'] . ':' . $x['line']; } return implode(' ', $o); }
function g(): string { return f(); }
echo g(), "\n";
