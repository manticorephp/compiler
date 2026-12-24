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
class LongEnoughControllerName { public function go(): int { return 1; } }
function erased(array $a, string $n): int { return $a[$n] ?? -1; }
function run(string $name, Closure $f): void { for ($i = 0; $i < 1000; $i++) { $f(); } $m = memory_get_usage(); for ($i = 0; $i < 300000; $i++) { $f(); } echo $name, ' ', memory_get_usage() - $m < 1000000 ? 'flat' : 'grows', ' ', $f(), "\n"; }
$a = ['k' => 900000000000000];
run('local', fn () => loc($a, 'k'));
run('mixed', fn () => mixedGet($a, 'k'));
run('direct', fn () => direct($a, 'k'));
run('foreach', fn () => walk($a));
run('memo', fn () => memo('k'));
$cls = 'LongEnoughControllerName'; $m = 'go';
run('callable', function () use ($cls, $m) { return is_callable([$cls, $m]) ? 1 : 0; });
run('erased', fn () => erased($a, 'k'));
