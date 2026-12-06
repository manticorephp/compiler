<?php
// array_sum over elements the inline int / float sum does not take: cells, mixed int and float, an erased array.
function sum($xs) { return array_sum($xs); }
class A { public function sum(...$xs) { return array_sum($xs); } }
echo array_sum([1, 2.5, "3", true]), "\n";
echo sum([1, 2, 3]), " ", sum([0.5, 0.25]), " ", sum([]), "\n";
echo (new A)->sum(4, 5, 6), "\n";
$m = [];
for ($i = 0; $i < 4; $i++) { $m[] = $i % 2 ? $i : $i * 0.5; }
var_dump(array_sum($m));
var_dump(array_sum(json_decode('[1, 2, 3.5]', true)));
