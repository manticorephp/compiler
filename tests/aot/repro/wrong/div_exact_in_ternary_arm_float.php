<?php
// An exact integer division in a ternary arm joined with an int arm yields float instead of php's int.
// issue: #777
$m = [];
for ($i = 0; $i < 4; $i++) { $m[] = $i % 2 ? $i : $i / 2; }
var_dump($m[0], $m[2]);
