<?php
// intval($s, $base) with a run-time base: 10 reads php's numeric string, others strtol.
function g(string $s, int $base) { var_dump(intval($s, $base)); }
g('1e3', 10);
g(' 12abc', 10);
g('ff', 16);
g('0x1A', 16);
g('0x1A', 0);
g('0b11', 0);
g('777', 8);
