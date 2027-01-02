<?php
// A bool temporary bound to an int reference, and an int one to a bool reference: the callee gets its own type's value.
function ci(int &$x): string { $x += 2; return json_encode($x); }
function cb(bool &$x): string { return json_encode([$x, $x === true, !$x]); }
function i(int $n): int { return $n * 5; }
function b(int $n): bool { return $n > 0; }
echo @ci(b(1)), @ci(b(0)), @ci(i(1)), "\n";
echo @cb(i(0)), @cb(i(3)), @cb(b(3)), "\n";
