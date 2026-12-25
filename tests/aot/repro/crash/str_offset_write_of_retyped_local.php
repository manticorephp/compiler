<?php
// `$t[1] = $o` on a string SIGSEGVs (array write on LLVM; native refuses it) when `$o` is later assigned an int in a loop.
// issue: #1073
function f(): void {
    $o = "x";
    $t = '..';
    $t[1] = $o;
    echo $t, "\n";
    for ($i = 0; $i < 3; $i++) {
        $o = $i;
        echo $o;
    }
    echo "\n";
}
f();
