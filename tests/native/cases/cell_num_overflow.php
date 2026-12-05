<?php
// Inline 48-bit edges, counted BIGINT boxes, int64 overflow promoting to float.
function n(int $v): int|float { return $v === 12345 ? 0.5 : $v; }
function big(int $v): int|float { return $v === 12345 ? 0.5 : $v * 1; }
$e = n(140737488355327);          // 2^47 - 1
echo $e + 1, "\n";
echo n(-140737488355328) - 1, "\n";
echo $e + $e, "\n";
echo n(1073741824) * n(1073741824), "\n";
echo n(PHP_INT_MAX) + 1, "\n";
echo n(PHP_INT_MIN) - 1, "\n";
echo n(PHP_INT_MAX) * 2, "\n";
echo n(3037000500) * n(3037000500), "\n";
echo -n(PHP_INT_MIN), "\n";
echo -n(-140737488355328), "\n";
$b = big(PHP_INT_MAX);
echo $b, " ", $b - 1, " ", $b - PHP_INT_MAX, "\n";
$c = n(PHP_INT_MAX - 5);
$s = n(0);
for ($i = 0; $i < 10; $i++) { $s = $s + $c; }
echo $s, "\n";
