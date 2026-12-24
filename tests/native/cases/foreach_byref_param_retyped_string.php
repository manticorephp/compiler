<?php
// Retyping a by-ref foreach'd array param after the loop crashes the binary.
function a(array $r) { foreach ($r as &$v) { $v *= 2; } $r = implode("-", $r); return $r; }
echo a([1, 2, 3]), "\n";
function b(array $r) { foreach ($r as &$v) { $v += 1; } $c = $r; $r = count($c); return $r; }
$x = [1, 2, 3];
echo a($x), " ", b($x), " ", implode(",", $x), "\n";
