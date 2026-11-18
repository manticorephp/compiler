<?php
// A raw int element whose bits look like a REF cell (0xFFF9...) is dereferenced as a pointer by array ===, ==, <=>, array_values and spread.
// issue: #752
$v = $argc - 1970324836974593 + 16;
$a = [$v, 1];
$b = [$v, 1];
var_dump($a === $b);
var_dump($a == $b);
var_dump($a <=> $b);
var_dump(array_values($a)[0]);
var_dump([...$a][0]);
var_dump(\in_array($v, $a, true));
foreach ($a as $x) {
    echo $x, "\n";
}
