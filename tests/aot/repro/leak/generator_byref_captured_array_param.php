<?php
// A generator that captures its typed array param by reference leaks the array on every call.
// issue: #1003
function gcap(array $a) { $f = function () use (&$a) { $a[] = 3; }; $f(); yield count($a); }
function spin(int $c) { for ($i = 0; $i < $c; $i++) { foreach (gcap([str_repeat("z", 4000)]) as $v) {} } }
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
