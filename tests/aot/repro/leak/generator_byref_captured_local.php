<?php
// A local of a generator captured by reference leaks its reference box and value on every call on the LLVM backend.
// issue: #1034
function g() { $list = [str_repeat('z', 400)]; $f = function () use (&$list) { return count($list); }; yield $f(); }
function spin(int $n): void { for ($i = 0; $i < $n; $i++) { foreach (g() as $v) {} } }
spin(200);
$m = memory_get_peak_usage();
spin(50000);
echo memory_get_peak_usage() - $m < 8000000 ? "flat" : "leak", "\n";
