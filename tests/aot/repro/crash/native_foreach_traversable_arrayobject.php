<?php
// native: foreach over a Traversable-typed value with an ArrayObject in the program crashes the compiler (segfault in the per-class walk).
// issue: #859
// @native
function run(\Traversable $t): string { $o = ''; foreach ($t as $k => $h) { $o .= $k . $h; } return $o; }
$ao = new ArrayObject([1]);
echo run(new ArrayIterator(['a' => 'A', 'b' => 'B'])), ' ', run($ao), "\n";
