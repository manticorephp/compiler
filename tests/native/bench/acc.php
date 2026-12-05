<?php
// int|float accumulator 3e7 + int twin.
function pick(int $i): int|float { return $i % 7 === 0 ? 0.5 : $i; }
$s = 0; $t = 0;
for ($i = 0; $i < 30000000; $i++) { $s += pick($i); }
for ($i = 0; $i < 30000000; $i++) { $t += $i & 7; }
echo $s, " ", $t, "\n";
