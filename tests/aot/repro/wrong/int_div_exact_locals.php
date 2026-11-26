<?php
// An exact division of two int locals (`$m / $p`, neither folded) yields float on both backends instead of php's int.
// issue: #828
$m = -932610;
$p = (int)"1";
var_dump($m / $p);
$a = (int)"6";
$b = (int)"3";
var_dump($a / $b, $a / (int)"4");
