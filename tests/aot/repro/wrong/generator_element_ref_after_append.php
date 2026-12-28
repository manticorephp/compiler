<?php
// a reference to an array element held by a generator writes into the old buffer after an append
// issue: #1124
function c() { $x = [1, 2]; $r = &$x[1]; yield $r; $x[] = 3; $r = 9; yield $x[1]; }
foreach (c() as $i) echo $i, " ";
echo "\n";
