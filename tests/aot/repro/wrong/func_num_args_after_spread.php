<?php
// func_num_args() counts an unpacked argument list as one argument
// issue: #1014
function f($a, $b = 2, ...$r) { echo func_num_args(), "\n"; }
$x = [3, 4]; f(1, 2, ...$x); $e = []; f(1, 2, ...$e); f(1, ...$x);
