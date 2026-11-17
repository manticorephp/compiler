<?php
// Inlined callees that touch a global and a static local (static boxes).
$counter = 0;
function bump(): void { global $counter; $counter++; }
function tick(): int { static $n = 0; $n++; return $n; }
function &cellRef(): int { static $c = 10; return $c; }
function addTo(int $k): void { $r = &cellRef(); $r += $k; }
$t = 0;
for ($i = 0; $i < 200000; $i++) { bump(); $t = tick(); addTo($i & 3); }
echo $counter, " ", $t, " ", cellRef(), "\n";
