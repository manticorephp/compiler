<?php
// A generator iterated by `foreach (gen() as …)` is freed at the end of the scope, not when the loop ends: its finally runs late.
// issue: #765
function k(string $s) { try { yield $s . "1"; yield $s . "2"; } finally { echo "fin $s\n"; } }
foreach (k("a") as $v) { echo $v, "\n"; break; }
echo "after break\n";
