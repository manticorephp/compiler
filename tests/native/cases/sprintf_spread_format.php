<?php
// `sprintf(...$parts)` / `printf(...$parts)`: the format is the spread's first element (symfony's deprecation messages)
function d(array $dep): string { return \sprintf('Since %s %s: %s', $dep[0], $dep[1], \sprintf(...\array_slice($dep, 2))); }
echo d(['pkg', '1.2', 'The "%s" is %s.', 'x', 'old']), "\n";
$p = ['%05.1f|%s|%d', 3.14159, 'y', 42];
$n = printf(...$p);
echo "\n", $n, "\n";
