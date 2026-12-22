<?php
// Writing `$x` after a `$x = &$a[0]` that did not run (branch not taken) segfaults on the LLVM backend.
// issue: #974
function f(bool $b): void { $a = [1]; if ($b) { $x = &$a[0]; } $x = 2; echo $a[0], " ", $x, "\n"; }
f(false);
f(true);
