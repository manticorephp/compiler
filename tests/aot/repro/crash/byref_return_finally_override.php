<?php
// A by-reference function whose finally block returns over the try's return crashes.
// issue: #1052
function &f() {
    $x = str_repeat('a', 20);
    $y = str_repeat('b', 20);
    try { return $x; } finally { return $y; }
}
for ($i = 0; $i < 3; $i++) echo f(), "\n";
