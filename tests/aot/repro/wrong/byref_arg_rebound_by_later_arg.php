<?php
// A by-reference argument whose variable a later argument rebinds still writes the variable it was bound to first.
// issue: #1185
function f(&$a, $b): void
{
    $a = "written";
}

function run(): void
{
    $z = "z";
    $r = "r";
    f($r, $r = &$z);
    var_dump($z, $r);
}

run();
