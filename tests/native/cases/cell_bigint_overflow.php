<?php
// A BIGINT cell (an int past 48 bits) on either side of + - * and ++ / -- overflows into a float, as in php.
function big(int $i): int|float { return $i === 0 ? PHP_INT_MAX : ($i === 1 ? 0.5 : ($i === 9 ? PHP_INT_MIN : $i)); }
$b = big(0); $c = $b + big(2); echo $c, "\n";
$c = big(2) + $b; echo $c, "\n";
$c = $b - big(-2); echo $c, "\n";
$c = big(-2) - $b; echo $c, "\n";
$c = $b * big(2); echo $c, "\n";
$c = big(3) * $b; echo $c, "\n";
$m = -big(9); echo $m, "\n";
$m = big(9) - big(3); echo $m, "\n";
$d = big(0); $d++; echo $d, "\n";
$e = big(9); $e--; echo $e, "\n";
$f = big(0); ++$f; echo $f, "\n";
$g = big(0) + 1; echo $g, "\n";
$h = big(0) - (-1); echo $h, "\n";
$k = big(9) * -1; echo $k, "\n";
$s = big(4) + big(5); echo $s, "\n";
$t = big(0) + big(1); echo $t, "\n";
