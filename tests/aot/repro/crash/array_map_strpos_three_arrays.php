<?php
// LLVM: array_map('strpos', ...) over three arrays fails to compile with "Undefined array key 1"
// issue: #1097
$h = ["abcabc"];
$q = ["b"];
$o = [2];
var_dump(array_map('strpos', $h, $q, $o));
