<?php
// A generator closure whose captured value a conditional `=&` rebinds keeps the capture on the path not taken.
$s = str_repeat("s", 100);
$f = function (int $c) use ($s) { if ($c < 0) { $a = ["k"]; $s = &$a[0]; } yield strlen($s); };
foreach ([0, -1] as $c) foreach ($f($c) as $v) echo $v, " ";
echo "\n";
$g = function (int $c) use ($s) { if ($c < 0) { $a = ["k"]; $s = &$a[0]; } return strlen($s); };
echo $g(0), " ", $g(-1), "\n";
