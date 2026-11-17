<?php
function f(int $n): int {
    if ($n > 2) {
        throw new RuntimeException("boom");
    }
    return f($n + 1) + 1;
}
echo "before\n";
echo f(0), "\n";
echo "after\n";
