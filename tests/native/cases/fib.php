<?php
function fib(int $n): int { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }
echo fib(30), "\n";
echo fib(1), " ", fib(0), " ", fib(10), "\n";
