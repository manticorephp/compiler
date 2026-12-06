<?php
// LLVM: sprintf(...$parts) / printf(...$parts) with the format inside the spread prints a pointer / Array instead of the formatted string.
// issue: #865
function d(array $dep): string { return \sprintf('Since %s %s: %s', $dep[0], $dep[1], \sprintf(...\array_slice($dep, 2))); }
echo d(['pkg', '1.2', 'The "%s" is %s.', 'x', 'old']), "\n";
$p = ['%05.1f|%s|%d', 3.14159, 'y', 42];
$n = printf(...$p);
echo "\n", $n, "\n";
