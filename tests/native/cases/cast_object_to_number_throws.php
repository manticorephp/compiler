<?php
// (float) / (int) of an object: php warns "Object of class C could not be converted to float|int" and answers 1; Manticore throws
final class P { public int $x = 1; }
function f(P $o): float { return (float)$o; }
function g(P $o): int { return (int)$o; }
function dedupe(array $xs, int $flags): array { return array_unique($xs, $flags); }
foreach (['f', 'g'] as $fn) {
    try {
        echo $fn(new P()), "\n";
    } catch (Error $e) {
        echo get_class($e), ': ', $e->getMessage(), "\n";
    }
}
echo count(dedupe([1, 2, 2, 3], 1)), "\n";
