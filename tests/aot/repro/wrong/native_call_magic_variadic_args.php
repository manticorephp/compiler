<?php
// native: __call receives the variadic argument pack as one nested array when another class declares the method variadic.
// issue: #883
// @native
class V { public function va(int ...$xs): int { return array_sum($xs); } }
class M { public function __call($n, $a) { return $n . json_encode($a); } }
function f(mixed $o): string { return (string)$o->va(1, 2, 3); }
echo f(new V), "\n", f(new M), "\n";
