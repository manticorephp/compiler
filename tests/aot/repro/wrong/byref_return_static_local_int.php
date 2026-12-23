<?php
// A function returning by reference a static local that starts null and is assigned an int reads back as the raw tagged word.
// issue: #1050
function &f(int $i) { static $z = null; $z = $i; return $z; }
$r = f(5);
echo $r + 1, "\n";
echo f(7), "\n";
