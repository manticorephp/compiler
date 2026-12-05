<?php
// by-ref param / raw element retyped through a dynamic by-ref target
$fs = [function (&$x) { $x = "s" . $x; }, function (&$x) { $x = [$x]; throw new Exception("e"); }];
function viaInt(array $fs, int $w, int &$p) { $f = $fs[$w]; $f($p); }
function viaAny(array $fs, int $w, &$p) { $f = $fs[$w]; $f($p); }
function elem(array $fs, int $w) { $xs = [1, 2, 3]; $f = $fs[$w]; $f($xs[1]); var_dump($xs); }
function elemS(array $fs, int $w) { $xs = ['a' => 1.5]; $f = $fs[$w]; $f($xs['a']); var_dump($xs); }
function refEach(array $fs, int $w) { $xs = [1, 2]; $f = $fs[$w]; foreach ($xs as &$v) { $f($v); } unset($v); var_dump($xs); }
$n = 5;
viaInt($fs, 0, $n);
var_dump($n);
$m = 6;
viaAny($fs, 0, $m);
var_dump($m);
elem($fs, 0);
elemS($fs, 0);
refEach($fs, 0);
$q = 7;
try { viaInt($fs, 1, $q); } catch (Exception $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
var_dump($q);
try { elem($fs, 1); } catch (Exception $e) { echo get_class($e), ' ', $e->getMessage(), "\n"; }
