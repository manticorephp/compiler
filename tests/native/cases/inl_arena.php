<?php
// A string-building callee inlined into a loop: temporaries released per iteration.
function label(int $i): string { return 'item-' . $i . ':' . ($i * 2); }
function width(int $i): int { return strlen(label($i)); }
$t = 0;
for ($i = 0; $i < 200000; $i++) { $t += width($i); }
echo $t, "\n";
$m1 = memory_get_peak_usage();
for ($i = 0; $i < 400000; $i++) { $t += width($i); }
echo $t, " ", ((memory_get_peak_usage() - $m1) >> 20) < 3 ? "flat" : "LEAK", "\n";
