<?php
function n(int $x): int { return $x - 5; }
function pad(string $s, int $k): string { return str_repeat(strtoupper($s), $k); }
echo pad("ab", 2), "\n";
echo pad("ab", n(5)), "|\n";
echo pad("cd", n(2)), "\n";
echo "unreached\n";
