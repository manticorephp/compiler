<?php
// An object param captured by reference leaks when the closure returns one of its properties.
// issue: #1006
class O { public function __construct(public string $s) {} }
function f(O $a) { $c = function () use (&$a) { return $a->s; }; return $c(); }
function spin(int $c) { for ($i = 0; $i < $c; $i++) { f(new O(str_repeat("z", 4000))); } }
spin(200);
$m = memory_get_peak_usage();
spin(20000);
echo memory_get_peak_usage() - $m < 20000000 ? "flat" : "leak", "\n";
