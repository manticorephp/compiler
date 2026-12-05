<?php
// `$r = yield from $gen` leaks every value the inner generator yields: the delegation loop inside the expression gets no drops.
// issue: #766
function inner(int $n) { for ($i = 0; $i < $n; $i++) { yield "k$i" => str_repeat("x", $i + 10); } return "in" . $n; }
function outer(int $n) { $r = yield from inner($n); yield strlen($r); }
function run(int $n): int { $t = 0; for ($i = 0; $i < $n; $i++) { foreach (outer(3) as $v) { $t += is_int($v) ? $v : strlen($v); } } return $t; }
run(1000);
$m1 = memory_get_peak_usage();
run(200000);
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
