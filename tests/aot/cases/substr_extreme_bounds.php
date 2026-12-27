<?php

// substr with a start or length at the ends of the int range clamps to the string.

function cut(string $s, int $start, ?int $length): string
{
    return substr($s, $start, $length);
}

foreach ([[1, PHP_INT_MAX], [-2, PHP_INT_MAX], [1, PHP_INT_MIN], [PHP_INT_MIN, 2], [PHP_INT_MAX, 2], [PHP_INT_MAX, PHP_INT_MAX], [1, null]] as [$start, $length]) {
    echo '[', cut('abcdef', $start, $length), "]\n";
}
