<?php
// A missing array element passed to a typed by-reference parameter (`inc(int &$n)` with `inc($m[2])`) is vivified as 0 instead of raising php's TypeError for null.
// issue: #758
function inc(int &$n): void
{
    $n++;
}
$m = [];
try {
    inc($m[2]);
    echo "no error ", $m[2], "\n";
} catch (TypeError $e) {
    echo "TypeError\n";
}
