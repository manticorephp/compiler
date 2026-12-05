<?php
// ?int / ?float / ?bool params (numeric cells holding null and bool) in arithmetic and echo.
function inc(?int $x): int|float { return $x + 1; }
function half(?float $x): int|float { return $x * 0.5; }
function flag(?bool $b): int|float { return $b + 10; }
function show(?int $x): void { echo "[", $x, "]"; }
echo inc(null), " ", inc(41), "\n";
echo half(null), " ", half(5.0), "\n";
echo flag(true), " ", flag(false), " ", flag(null), "\n";
show(null); show(7); echo "\n";
function neg(?bool $b): int|float { return -$b; }
echo neg(true), " ", neg(null), "\n";
