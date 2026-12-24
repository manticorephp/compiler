<?php
// Native: an unused parameter passed on the stack makes the ones after it read the slot before their own.
// issue: #1102
// @native
function g(int $a, int $b, int $c, int $d, int $e, int $f, int $g, int $h, int $unused, string $o): void {
    $min = 1.5;
    echo $o, "\n";
    echo sprintf("%.1f", $min), "\n";
}
g(1, 2, 3, 4, 5, 6, 7, 8, 9, "x");
