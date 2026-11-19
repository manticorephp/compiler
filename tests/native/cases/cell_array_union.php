<?php
// `+` of two array cells is php's union (keys of the left win), whatever the element classes; `$c[k] += $cell`.
function mk(): mixed { return ["a" => 1]; }
function mk2(): mixed { return ["b" => 2, "a" => "no"]; }
function mk3(): mixed { return [5 => 1.5]; }
$a = mk(); $b = mk2();
$a += $b;
echo json_encode($a), "\n";
$c = mk3(); $d = mk();
$c += $d;
echo json_encode($c), "\n";
$n = ["k" => mk()];
$n["k"] += mk2();
echo json_encode($n), "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) { $q = mk(); $r = mk2(); $q += $r; }
echo count($q), memory_get_peak_usage() - $m0 < 2000000 ? " flat" : " leak", "\n";
