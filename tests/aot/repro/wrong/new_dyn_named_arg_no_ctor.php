<?php
// Native: `new $c(...)` passes named arguments positionally, so a class without a constructor accepts `x: 1` (php: Unknown named parameter $x).
// issue: #831
// @native
class Plain { public int $v = 5; }
$c = $argc > 0 ? 'Plain' : 'X';
try {
    $o = new $c(x: 1);
    echo get_class($o), "\n";
} catch (Error $e) {
    echo $e->getMessage(), "\n";
}
