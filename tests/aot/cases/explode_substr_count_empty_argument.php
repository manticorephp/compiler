<?php
// explode() and substr_count() refuse an empty separator / needle: as a literal, with a limit, from
// a mixed value, inside a function whose caller catches, and in a loop that goes on afterwards.

function parts(mixed $sep, string $s): int { return count(explode($sep, $s)); }
function hits(string $s, mixed $needle): int { return substr_count($s, $needle); }

foreach (['a', '', ',', "\0"] as $x) {
    try { echo parts($x, "a,b\0c"), "\n"; } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
    try { echo hits("a,b\0ca", $x), "\n"; } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
}

try { explode('', 'abc'); echo "not reached\n"; } catch (ValueError $e) { echo get_class($e), "\n"; }
$empty = substr('x', 1);
try { print_r(explode($empty, 'abc', -1)); } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
try { substr_count('abc', ''); echo "not reached\n"; } catch (ValueError $e) { echo get_class($e), "\n"; }
try { substr_count('', $empty, 0); echo "not reached\n"; } catch (ValueError $e) { echo $e->getMessage(), "\n"; }
echo substr_count('', 'a'), count(explode(',', '')), "\n";
