<?php
// Native backend: call_user_func_array with [&$m] into an `array &$m` parameter raises "must be passed by reference"
// issue: #804
// @native
function tag(array &$m, string $k): void { $m[$k] = \strtoupper($k); }
$fs = ['tag'];
$m = [];
$g = $fs[0];
\call_user_func_array($g, [&$m, 'b']);
echo \json_encode($m), "\n";
