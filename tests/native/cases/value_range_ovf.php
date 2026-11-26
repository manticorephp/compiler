<?php
// Value ranges drop the overflow check of a `+ - *` that cannot overflow (masked / byte / argc operands, loop-carried
// values) and keep it where it can: ArithmeticError "Integer overflow" (the native superset rule; no php oracle there).
function masked(int $x, int $y): int { return ($x & 0x7FFFFFFF) * ($y & 0x7FFFFFFF) + ($x & 0xFF) - ($y & 0xFFFF); }
function wide(int $x, int $y): int { return ($x & 0xFFFFFFFF) * ($y & 0xFFFFFFFF); }
function top(int $x): int { return ($x & 0x7FFFFFFFFFFFFFFF) + 1; }
function bytes(string $s): int { $h = 0; for ($i = 0; $i < strlen($s); $i++) { $h = (($h * 31) + ord($s[$i])) & 0xFFFFFF; } return $h; }
function loopc(int $seed): int { $a = $seed & 0xFFFF; for ($i = 0; $i < 1000; $i++) { $a = ($a * 3 + ($i & 7)) & 0x3FFFFFFF; } return $a; }
function grow(int $n): int { $a = 1; for ($i = 0; $i < $n; $i++) { $a = $a * 2; } return $a; }
foreach ([[3, 5], [PHP_INT_MAX, PHP_INT_MAX], [-1, -1], [PHP_INT_MIN, 7]] as [$x, $y]) {
    echo masked($x, $y), "\n";
}
echo wide(0x12345, 0x6789), "\n";
try { echo wide(-1, -1), "\n"; } catch (ArithmeticError $e) { echo "wide: ", $e->getMessage(), "\n"; }
echo top(41), "\n";
try { echo top(PHP_INT_MAX), "\n"; } catch (ArithmeticError $e) { echo "top: ", $e->getMessage(), "\n"; }
echo bytes("hello, world"), " ", loopc(12345), " ", loopc($argc), " ", grow(62), "\n";
try { echo grow(63), "\n"; } catch (ArithmeticError $e) { echo "grow: ", $e->getMessage(), "\n"; }
$acc = $argc;
for ($i = 0; $i < 100; $i++) { $acc = ($acc * 3 + ($i & 7)) & 0x3FFFFFFF; }
echo $acc, "\n";
