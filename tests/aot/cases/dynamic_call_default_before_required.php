<?php
// a function named at run time whose default stands before a required parameter: php asks for every argument up to it
function f($a, $b = 1, $c) { return $a . $b . $c; }
$n = $argc > 5 ? 'strtoupper' : 'f';
echo $n('x', 'y', 'z'), "\n";
try {
    echo $n('x', 'y'), "\n";
} catch (ArgumentCountError $e) {
    echo get_class($e), "\n";
}
