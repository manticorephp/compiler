<?php
function d(int $a, int $b): int { return intdiv($a, $b); }
echo d(PHP_INT_MIN + 1, -1), "\n";
echo d(PHP_INT_MIN, -1), "\n";
