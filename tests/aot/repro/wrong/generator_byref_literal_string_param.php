<?php
// LLVM: a generator that stores its by-value string param by reference in an array literal yields a garbage float.
// issue: #1010
function gl(string $a) { $r = [&$a]; yield $r[0]; }
foreach (gl("qqq") as $g) echo $g, "\n";
