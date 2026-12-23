<?php
// Partial application of an unknown callee does not write a by-ref parameter back
// issue: #1024
$f = function (string &$x) { $x .= "b"; };
$p = $f(?);
$s = "a"; $p($s); echo "$s\n";
