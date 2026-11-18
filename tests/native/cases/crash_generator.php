<?php
// Crash backtrace through a generator: the resume function carries the generator's name and line table, so a fault
// in its body (here a raw read of address 0 after a yield) prints the body's frame, the protocol method that resumed
// it and the caller. Superset: expected by hand.
function rows(int $p) {
    yield 1;
    $v = peek_i32($p, 0);
    yield $v;
}
foreach (rows(0) as $r) {
    echo $r, "\n";
}
