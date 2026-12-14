<?php
// A function reachable by a string call gets its array param narrowed from static call sites, so the dynamic call throws.
function myfirst(array $array): mixed { foreach ($array as $v) { return $v; } return null; }
function pick(string $f, array $args): mixed { return $f(...$args); }
echo json_encode(myfirst([[1, 2], [3]])), "\n";
$n = 'my' . 'first';
echo json_encode(pick($n, [['h' => 'localhost']])), "\n";
