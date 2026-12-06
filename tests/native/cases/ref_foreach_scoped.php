<?php
$a = [1, 2, 3];
foreach ($a as &$v) { $v *= 2; }
unset($v);
echo $a[0], $a[1], $a[2], "\n";
$f = [1.5, 2.5];
foreach ($f as &$x) { $x = $x * 2.0; }
unset($x);
echo $f[0], " ", $f[1], "\n";
$s = ["a", "b", "c"];
foreach ($s as &$e) { $e = $e . $e; }
unset($e);
echo implode(",", $s), "\n";
$m = ["x" => 1, "y" => 2];
foreach ($m as $k => &$w) { $w = $w + 10; }
unset($w);
echo $m["x"], " ", $m["y"], "\n";
$n = [[1], [2, 3]];
foreach ($n as &$row) { $row[] = 9; }
unset($row);
echo count($n[0]), count($n[1]), $n[1][2], "\n";
$b = [1, 2, 3, 4, 5];
foreach ($b as $i => &$y) {
    if ($i === 1) { continue; }
    if ($i === 3) { break; }
    $y = 0;
}
unset($y);
echo $b[0], $b[1], $b[2], $b[3], $b[4], "\n";
$c = [1, 2];
$d = $c;
foreach ($c as &$z) { $z = 7; }
unset($z);
echo $c[0], $d[0], "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $t = ["p" . $i, "q"];
    foreach ($t as &$u) { $u = $u . "!"; }
    unset($u);
}
echo $t[0], "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
