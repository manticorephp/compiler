<?php
function neg(int $x): int { return -$x; }
function lim(): int { return -9223372036854775807 - 1; }
$a = -5;
echo $a, " ", neg($a), " ", neg(7), " ", $a * 3, " ", $a - 10, " ", -$a + -$a, "\n";
echo 9223372036854775807, " ", lim(), "\n";
echo -1, " ", -4096, " ", -4095, " ", 4096, " ", -65536, " ", -65537, " ", 0x12345678abcd, " ", -0x12345678abcd, "\n";
$m = lim();
echo $m + 1, " ", $m % -1, "\n";
