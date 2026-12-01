<?php
// foreach over a Traversable-typed value with an ArrayObject in the program walks each class at run time.
function run(\Traversable $t): string { $o = ''; foreach ($t as $k => $h) { $o .= $k . $h; } return $o; }
$ao = new ArrayObject([1]);
echo run(new ArrayIterator(['a' => 'A', 'b' => 'B'])), ' ', run($ao), "\n";
