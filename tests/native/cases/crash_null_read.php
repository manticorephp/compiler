<?php
// Crash backtrace: a raw read of address 0 faults (SIGSEGV); the handler prints every frame with its file and line,
// inlined or not, to stderr and re-raises, so the exit status is the signal's (139). Superset: expected by hand.
function inner(int $p): int {
    return peek_i32($p, 0);
}
function outer(int $p): int {
    $r = inner($p) + 1;
    return $r * 2;
}
echo outer(0), "\n";
