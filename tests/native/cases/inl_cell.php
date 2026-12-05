<?php
// Cell values across an inlined seam: int|float returns, BIGINT temps, string cells.
function step(int $i): int|float { return ($i & 7) === 0 ? 0.5 : 1; }
function big(int $i): int|float { return $i === 3 ? 1 << 50 : $i; }
function pick(int $i): int|string { return $i % 2 === 0 ? $i : 'n' . $i; }
$a = 0;
for ($i = 0; $i < 100000; $i++) { $a = $a + step($i); }
echo $a, "\n";
$b = 0;
for ($i = 0; $i < 6; $i++) { $b = $b + big($i); echo $b, "\n"; }
$s = '';
for ($i = 0; $i < 6; $i++) { $s .= pick($i); }
echo $s, "\n";
