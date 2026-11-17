<?php
// An int cell holding 2 passed to a bool parameter yields false instead of true.
// issue: #722
function f(bool $x): string { return $x ? "true" : "false"; }
$m = [2, 'a'];
foreach ($m as $v) { if (is_int($v)) { echo f($v), "\n"; } }
echo f($m[0]), "\n";
