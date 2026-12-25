<?php
// LLVM: is_callable([$class, $method]) with run-time strings leaks on every call.
// issue: #1105
class LongEnoughControllerName { public function go(): int { return 1; } }
$c = 'LongEnoughControllerName'; $mm = 'go';
for ($i = 0; $i < 1000; $i++) { is_callable([$c, $mm]); }
$m = memory_get_peak_usage();
for ($i = 0; $i < 1000000; $i++) { is_callable([$c, $mm]); }
echo memory_get_peak_usage() - $m < 4000000 ? "flat\n" : "grows\n";
