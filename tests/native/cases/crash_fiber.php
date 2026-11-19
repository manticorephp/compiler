<?php
// Crash backtrace inside a fiber: a fault in a function the fiber runs prints its frames on the fiber stack, down to
// the stack's base frame (nrt_fiber_start), where the walk stops (its frame pointer is 0). Superset: expected by hand.
function leaf(int $p): int {
    return peek_i32($p, 0);
}
function body(int $p): int {
    Fiber::suspend(1);
    return leaf($p) + 1;
}
$f = new Fiber(fn(int $p) => body($p));
echo $f->start(0), "\n";
$f->resume();
