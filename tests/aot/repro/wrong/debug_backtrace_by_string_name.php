<?php
// The LLVM backend: `debug_backtrace` called through a string variable is an undefined function, and as a `callable` argument adds a frame.
// issue: #1076
function viaCallable(callable $f): int { return count($f()); }
function viaString(string $f): int { return count($f()); }
echo viaCallable('debug_backtrace'), "\n";
echo viaString('debug_backtrace'), "\n";
