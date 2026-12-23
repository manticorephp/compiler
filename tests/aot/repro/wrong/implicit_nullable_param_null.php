<?php
// An implicitly nullable parameter (int $n = null) turns a passed null into 0
// issue: #1022
function i($x, int $n = null) { return $x . ($n ?? "null"); }
echo i(1, null), " ", i(2), "\n";
