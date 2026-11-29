<?php
// Reading a missing array key returns 0 instead of throwing OutOfBoundsException (where php warns, we throw).
// issue: #718
function at(array $a, int $i): int { return $a[$i]; }
function byKey(array $m, string $k): int { return $m[$k]; }
try { echo at([1, 2], 5), "\n"; } catch (\OutOfBoundsException $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
try { echo byKey(['x' => 1], 'y'), "\n"; } catch (\OutOfBoundsException $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; }
$m = ['x' => 1];
echo isset($m['y']) ? "set\n" : "unset\n";
echo $m['y'] ?? "default", "\n";
echo array_key_exists('y', $m) ? "has\n" : "missing\n";
