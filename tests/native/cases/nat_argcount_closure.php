<?php
// A closure call that leaves out a required argument raises ArgumentCountError natively.
$f = function (int $a, int $b) { return $a + $b; };
try {
    echo $f(1), "\n";
} catch (ArgumentCountError $e) {
    echo get_class($e), ': ', $e->getMessage(), "\n";
}
