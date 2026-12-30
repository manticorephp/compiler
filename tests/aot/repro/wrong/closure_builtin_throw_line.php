<?php
// An Error a builtin raises in a closure's first statement reports the line of the closure's call, not its own
// issue: #1152
$g = function ($x) {
    return intdiv(1, $x);
};
try {
    echo $g($argc - 1);
} catch (Error $e) {
    echo $e->getLine(), "\n";
}
