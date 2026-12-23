<?php
// A by-ref closure call prints "Array" when the same variable later holds another closure
// issue: #1013
function bump(string &$x): void { $x .= "b"; }
$p = function (string &$x) { bump($x); }; $s = "a"; $p($s); echo "$s\n";
for ($i = 0; $i < 3; $i++) { $p = (function ($v) { return function (string $k) use ($v) { return $v + strlen($k); }; })($i); echo $p("k"), "\n"; }
