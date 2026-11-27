<?php
// A shape's int field holding an int past 48 bits (a boxed one in a cell buffer) passes its claim.
/** @param array{0: int, 1: string} $r */
function show(array $r): string { return ($r[0] - 1) . ' ' . $r[1]; }
$rows = json_decode('[[9007199254740993, "a"], [1, "b"]]', true);
foreach ($rows as $r) { echo show($r), "\n"; }
echo show([PHP_INT_MAX, 'c']), "\n";
