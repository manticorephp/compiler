<?php
// a dynamic call with too few arguments: native getLine() answers the call site, LLVM says the function is undefined
// issue: #1118
function f($a) {}
$n = 'f';
try {
    $n();
} catch (ArgumentCountError $e) {
    echo $e->getLine(), "\n";
}
