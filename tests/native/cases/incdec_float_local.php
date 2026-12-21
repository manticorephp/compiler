<?php
// A float local steps by 1.0 through prefix and postfix ++ / -- (statement and value), globally and in a function.
$p = count([1, 2, 3, 4]) / 4.0;
--$p;
var_dump($p);
$q = 2.5;
var_dump($q++);
var_dump(++$q);
var_dump($q);
var_dump($q--);
$q++;
var_dump($q);
function steps(float $x): float
{
    $x++;
    $y = $x--;
    --$x;
    return $x + $y + ++$x;
}
var_dump(steps(0.25));
