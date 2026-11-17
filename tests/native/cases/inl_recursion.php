<?php
// Recursive and mutually recursive functions are never inlined into each other; small callers of them are.
function fib(int $n): int { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }
function even(int $n): bool { return $n === 0 ? true : odd($n - 1); }
function odd(int $n): bool { return $n === 0 ? false : even($n - 1); }
function fib2(int $n): int { return fib($n) * 2; }
echo fib(20), " ", fib2(15), " ", even(10) ? "e" : "o", odd(7) ? "o" : "e", "\n";
