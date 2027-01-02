<?php
// A by-ref foreach over a global array the body replaces stops early instead of walking the new array
// issue: #1192
$g = [null, null];
function rep(mixed &$x): void { global $g; static $n = 0; if ($n++ === 0) { $g = ['new', 'w']; $pad = [str_repeat('p', 8), [1]]; } $x = 5; echo $x, "\n"; }
foreach ($g as &$v) { rep($v); }
unset($v);
echo json_encode($g), "\n";
