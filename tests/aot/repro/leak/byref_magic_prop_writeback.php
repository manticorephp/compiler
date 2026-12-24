<?php
// Passing an overloaded property of an erased receiver to a `string &` parameter grows memory on every call.
// issue: #975
class M { private $d = []; public function __get($n) { return $this->d[$n] ?? str_repeat("g", 64); } public function __set($n, $v) { $this->d[$n] = $v; } }
class P { public $s; }
function reps(string &$s): void { $s = str_repeat("x", 64); }
function run($o, int $n): void { for ($i = 0; $i < $n; $i++) { reps($o->s); } }
$o = new M; run($o, 1000); $m0 = memory_get_peak_usage(); run($o, 200000);
echo (memory_get_peak_usage() - $m0) < 4000000 ? "flat\n" : "grows\n";
