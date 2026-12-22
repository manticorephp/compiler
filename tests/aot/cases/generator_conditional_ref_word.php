<?php
// A generator local rebound by a conditional `=&` releases the value it held in its frame word, on every exit.
function cond(int $i) { $a = [1]; $x = str_repeat("m", 1000); if ($i < 0) { $x = &$a[0]; } yield strlen($x); }
function each_(int $i) { $v = str_repeat("e", 1000); yield strlen($v); if ($i < 0) { $xs = ["a"]; foreach ($xs as &$v) { $w = &$v; } } }
function ret(int $i) { $x = str_repeat("r", 1000); if ($i < 0) { $a = [1]; $x = &$a[0]; } yield 0; return $x; }
function thr(int $i) { $x = str_repeat("t", 1000); if ($i < 0) { $a = [1]; $x = &$a[0]; } yield strlen($x); throw new Exception("x"); }
$sum = 0; $base = 0;
for ($i = 0; $i < 60000; $i++) {
    foreach (cond($i) as $n) { $sum += $n; }
    foreach (each_($i) as $n) { $sum += $n; }
    $g = ret($i); foreach ($g as $n) {} $sum += strlen($g->getReturn());
    foreach (ret($i) as $n) { break; }
    foreach (cond($i) as $n) { break; }
    ret($i);
    try { foreach (thr($i) as $n) { $sum += $n; } } catch (Exception $e) {}
    if ($i === 1000) { $base = memory_get_peak_usage(); }
}
echo $sum, "\n";
echo memory_get_peak_usage() - $base < 8000000 ? "flat" : "leak", "\n";
