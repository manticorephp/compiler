<?php
// The native backend refuses a by-value string param stored by reference in an array literal.
// @native
function f(string $a) { $r = [&$a]; $r[0] .= "x"; return $a; }
echo f("s"), "\n";
