<?php
// The native backend refuses a by-reference return of an element of an int array.
// issue: #1038
// @native
function &at(array &$a, int $i) { return $a[$i]; }
function t(): void { $a = [1, 2, 3]; $r = &at($a, 1); $r = 20; echo implode(',', $a), "\n"; }
t();
