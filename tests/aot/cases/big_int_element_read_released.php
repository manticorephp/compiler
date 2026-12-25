<?php
// Reading an int past 48 bits out of a typed array must not keep its box.
/** @param array<string, int> $a */
function loc(array $a, string $n): int { $hit = $a[$n] ?? -1; return $hit; }
/** @param array<string, int> $a */
function mixedGet(array $a, string $n): mixed { return $a[$n] ?? -1; }
/** @param array<string, int> $a */
function direct(array $a, string $n): int { return $a[$n]; }
/** @param array<string, int> $a */
function walk(array $a): int { $s = 0; foreach ($a as $v) { $s = $v; } return $s; }
function memo(string $n): int { /** @var array<string, int> $memo */ static $memo = []; $hit = $memo[$n] ?? -1; if ($hit >= 0) { return $hit; } $memo[$n] = (int)(900000000000000 + strlen($n)); return $memo[$n]; }
function erased(array $a, string $n): int { return $a[$n] ?? -1; }
// the closures return nothing: LLVM leaks a big int handed back by a Closure (tests/aot/repro/leak/closure_big_int_result)
function run(string $name, Closure $f): void { for ($i = 0; $i < 1000; $i++) { $f(); } $m = memory_get_usage(); for ($i = 0; $i < 300000; $i++) { $f(); } echo $name, ' ', memory_get_usage() - $m < 1000000 ? 'flat' : 'grows', "\n"; }
$a = ['k' => 900000000000000];
echo loc($a, 'k'), ' ', mixedGet($a, 'k'), ' ', direct($a, 'k'), ' ', walk($a), ' ', memo('k'), ' ', erased($a, 'k'), "\n";
run('local', function () use ($a): void { loc($a, 'k'); });
run('mixed', function () use ($a): void { $v = mixedGet($a, 'k'); });
run('direct', function () use ($a): void { direct($a, 'k'); });
run('foreach', function () use ($a): void { walk($a); });
run('memo', function (): void { memo('k'); });
run('erased', function () use ($a): void { erased($a, 'k'); });
