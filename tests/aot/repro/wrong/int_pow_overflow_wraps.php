<?php
// int ** int overflow wraps on the LLVM backend; php and the native backend promote to float
// issue: #823
function p(int $a, int $b) { return $a ** $b; }
var_dump(p(2, 63));
var_dump(p(3, 50));
var_dump(p(-2, 64));
