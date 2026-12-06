<?php
// Crash backtrace with a shadow stack: a program that builds exception traces keeps one, and the crash trace prints
// its PHP frames (callee and call line, innermost first) after the native frames. Superset: expected by hand.
function deep(int $p): int {
    return peek_i32($p, 0);
}
function mid(int $p): int {
    return deep($p) + 1;
}
$e = new LogicException("x");
echo strlen($e->getTraceAsString()) > 0 ? "" : "no trace\n";
echo mid(0), "\n";
