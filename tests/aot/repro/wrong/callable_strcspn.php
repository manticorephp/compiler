<?php
// strcspn() called through a dynamic callable string is "undefined function": a codegen builtin with no stdlib body.
// issue: #1072
foreach (['strlen', 'strcspn'] as $f) {
    echo $f, "\n";
    var_dump($f === 'strlen' ? $f('abc') : $f('the quick brown fox', 'qx'));
}
