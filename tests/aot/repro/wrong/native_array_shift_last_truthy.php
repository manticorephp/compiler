<?php
// Native: array_shift of the only element of a loop-built array leaves it truthy, so a while loop over it never ends.
// issue: #790
// @native
function drain(int $n): int
{
    $a = [];
    for ($i = 0; $i < $n; $i++) { $a[] = $i; }
    $s = 0;
    $c = 0;
    while ($a && $c < 5) { $s += array_shift($a); $c++; }
    return $c;
}
echo drain(1), "\n";
