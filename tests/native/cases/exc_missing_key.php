<?php
function at(array $a, int $i): int { return $a[$i]; }
function byKey(array $m, string $k): int { return $m[$k]; }
$m = ['x' => 1];
echo isset($m['y']) ? "set\n" : "unset\n";
echo $m['y'] ?? 7, "\n";
echo array_key_exists('y', $m) ? "has\n" : "missing\n";
echo at([1, 2], 1), byKey($m, 'x'), "\n";
echo at([1, 2], 5), "\n";
