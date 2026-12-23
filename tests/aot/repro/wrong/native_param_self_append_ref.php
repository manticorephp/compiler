<?php
// The native backend refuses an append to a typed array param that is also stored by reference in an array literal.
// issue: #1008
// @native
/** @param int[] $a */
function f(array $a) { $a[] = 5; $r = [&$a]; $r[0][] = 6; return implode(",", $a); }
echo f([1, 2]), "\n";
