<?php
// A numericCell accumulator: an int phase, then a float phase, over 1e6 iterations.
function step(int $i): int|float { return $i < 500000 ? $i : 0.5; }
$acc = 0;
for ($i = 0; $i < 1000000; $i++) {
    $acc = $acc + step($i);
}
echo $acc, "\n";
$p = 1;
for ($i = 1; $i < 30; $i++) {
    $p = $p * step($i) + 1;
}
echo $p, "\n";
