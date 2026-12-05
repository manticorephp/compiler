<?php
/** @param int[] $xs */
function push_sq(array &$xs, int $n): int { $xs[] = $n * $n; return \count($xs); }
/** @param array<string, string> $m */
function tag(array &$m, string $k): void { $m[$k] = \strtoupper($k); }
$xs = [1];
$fs = ['push_sq', 'tag'];
$f = $fs[0];
echo $f($xs, 3), ' ', \implode(',', $xs), "\n";
$m = [];
$g = $fs[1];
$g($m, 'a');
echo \json_encode($m), "\n";
