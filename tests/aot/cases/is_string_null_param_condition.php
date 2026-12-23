<?php
// a ?string holding null must not take the is_string() branch
function f(?string $h) { if (is_string($h)) echo "yes"; else echo "no"; echo "\n"; }
function g(?string $h = null) { if (!is_string($h)) { echo "not a string\n"; return; } echo "string $h\n"; }
function c(?string $h) { $x = function () use ($h) { if (is_string($h)) echo "yes"; else echo "no"; echo "\n"; }; $x(); }
f(null); f("a");
g(); g("b");
c(null); c("c");
