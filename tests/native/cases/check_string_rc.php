<?php
// @nbe-check
// NBE_CHECK: a string whose count a raw poke forced to 0 (standing in for an ownership bug) is released at the end
// of its scope: the check names the underflow, prints the frames above it, and aborts (SIGABRT, exit 134). Without
// NBE_CHECK the release goes unnoticed. Superset: expected written by hand.
function make(int $n): string {
    return str_repeat("ab", $n);
}
function bad(int $n): int {
    $s = make($n);
    poke_i64(str_bytes($s), -8, 0);
    return strlen($s);
}
echo bad(3), "\n";
