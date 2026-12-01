<?php
// A float operand of % and of intdiv() takes its int (symfony AbstractUnicodeString::pad).
function both(int $free, int $padLen): string
{
    $free /= 2;
    $right = ceil($free);
    $len = $right % $padLen;
    $a = str_repeat('ab', intdiv($right, $padLen)) . $len;
    $left = floor($free);
    $len = $left % $padLen;
    return $a . '|' . str_repeat('ab', intdiv($left, $padLen)) . $len;
}
echo both(7, 2), ' ', both(10, 3), "\n";
