<?php
// An `#[Ffi\Weak]` binding of a symbol no linked library has: the program links and the guarded call is never reached.
#[Ffi\Library('c'), Ffi\Symbol('mc_no_such_symbol'), Ffi\CType('int'), Ffi\Weak]
function no_such(#[Ffi\CType('int')] int $n): int { return -1; }
#[Ffi\Library('c'), Ffi\Symbol('abs'), Ffi\CType('int'), Ffi\Weak]
function c_abs(#[Ffi\CType('int')] int $n): int { return $n < 0 ? -$n : $n; }

function pick(int $n): int { return $n > 1000 ? no_such($n) : c_abs($n); }

echo pick(-7), ' ', pick(\strlen('abc')), "\n";
