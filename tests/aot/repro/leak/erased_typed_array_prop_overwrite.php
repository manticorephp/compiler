<?php
// Overwriting a typed `array` property through an erased receiver never releases the old array.
// issue: #976
class B { public array $a = []; }
function st($o, int $n): void { for ($i = 0; $i < $n; $i++) { $o->a = ["x" . $i]; } }
st(new B, 1000); $m0 = memory_get_peak_usage(); st(new B, 200000);
echo (memory_get_peak_usage() - $m0) < 4000000 ? "flat\n" : "grows\n";
