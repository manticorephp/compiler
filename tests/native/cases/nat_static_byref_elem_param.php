<?php
final class U { /** @param int[] $x */ public static function bump(array &$x): void { $x[] = 9; } }
/** @param array<int, int[]> $a */
function f(array $a): int { U::bump($a[0]); return count($a[0]); }
$m = [[1, 2], [3]];
echo f($m), ' ', count($m[0]), "\n";
