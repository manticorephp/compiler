<?php
// Value ranges learn from branches: the dominated side of `$n < 2` knows `$n >= 2` (half-bounded, `[2, +inf)`), so
// `$n - 1` / `$n - 2` lose their overflow check; where the open side can still cross, the check stays and raises
// ArithmeticError "Integer overflow" (the native superset rule; no php oracle there).
function fib(int $n): int { return $n < 2 ? $n : fib($n - 1) + fib($n - 2); }
function below(int $n): int { if ($n < 2) { return $n - 1; } return 0; }
function above(int $n): int { if ($n > 0) { return $n + 1; } return 0; }
function nonneg(int $n): int { if ($n >= 0) { return $n - PHP_INT_MAX; } return $n - PHP_INT_MAX; }
function boxed(int $n): int { if ($n < 100) { if ($n > -100) { return $n * 1000; } } return -1; }
function down(int $n): int { $s = 0; for ($i = $n; $i > 0; $i--) { $s += $i & 7; } return $s; }
function two(int $a, int $b): int { if ($a < $b) { return $b - 1; } return 0; }
function ne(int $n): int { if ($n !== PHP_INT_MIN) { return -1 - $n; } return 7; }
function dbl(int $n): int { while ($n > 0) { $n = $n + $n; } return $n; }
echo fib(20 + $argc), "\n";
echo below(-5), ' ', below(PHP_INT_MAX), "\n";
try { echo below(PHP_INT_MIN), "\n"; } catch (ArithmeticError $e) { echo 'below: ', $e->getMessage(), "\n"; }
echo above(41), "\n";
try { echo above(PHP_INT_MAX), "\n"; } catch (ArithmeticError $e) { echo 'above: ', $e->getMessage(), "\n"; }
echo nonneg(0), ' ', nonneg(PHP_INT_MAX), ' ', nonneg(-1), "\n";
try { echo nonneg(-2), "\n"; } catch (ArithmeticError $e) { echo 'nonneg: ', $e->getMessage(), "\n"; }
echo boxed(99), ' ', boxed(-99), ' ', boxed(PHP_INT_MAX), "\n";
echo down(1000 * $argc), ' ', two(3, 9), ' ', two(PHP_INT_MIN, PHP_INT_MIN), "\n";
echo ne(PHP_INT_MAX), ' ', ne(PHP_INT_MIN), "\n";
try { echo dbl(3), "\n"; } catch (ArithmeticError $e) { echo 'dbl: ', $e->getMessage(), "\n"; }
