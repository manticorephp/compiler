<?php
function add(int|float $a, int|float $b): int|float { return $a + $b; }
function mul(int|float $a, int|float $b): int|float { return $a * $b; }
function sub(int|float $a, int|float $b): int|float { return $a - $b; }
function neg(int|float $a): int|float { return -$a; }
function inc(int|float $a): int|float { $a++; return $a; }
function dec(int|float $a): int|float { $a--; return $a; }
function acc(int|float $x): int|float { $t = $x; $t += PHP_INT_MAX; $t += 1; return $t; }
function show(int|float $v): string { return (is_int($v) ? "int(" : "float(") . $v . ")"; }
$M = PHP_INT_MAX; $m = PHP_INT_MIN;
echo show(add($M, 1)), show(add($M, 0)), show(add($m, -1)), show(mul($M, 2)), show(mul(3037000499, 3037000499)), "\n";
echo show(mul($m, -1)), show(neg($m)), show(neg(5)), show(sub($m, 1)), show(sub(0, $m)), "\n";
echo show(inc($M)), show(dec($m)), show(inc(5)), show(inc(1.5)), "\n";
echo show(acc(0)), show(acc(5)), show(acc(0.5)), "\n";
echo show(add(140737488355327, 1)), show(add(-140737488355328, -1)), show(mul(1 << 24, 1 << 24)), show(mul(1 << 24, 1 << 40)), "\n";
function narrow(int|float $a): int { return $a + 0; }
function narrowf(int|float $a): float { return $a * 2; }
echo narrow(5), " ", narrow(7.0), " ", narrowf(3), " ", narrowf(1.5), "\n";
try { echo narrow(1.5), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { echo narrow(1e30), "\n"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
