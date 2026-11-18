<?php
// Calling a by-reference builtin through a string held in a variable (`$s = "sort"; $s($a);`) raises "Call to undefined function sort()".
// issue: #759
$a = [5, 3, 1];
$s = "sort";
$s($a);
echo implode(",", $a), "\n";
