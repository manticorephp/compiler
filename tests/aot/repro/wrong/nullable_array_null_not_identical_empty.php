<?php
// A null `?array` returned from a function compares `!== []` as equal: the null is read as the empty array.
// issue: #824
final class T {
    /** @return ?string[] */
    public function concreteOf(string $c): ?array { return $c === 'A' ? [$c] : null; }
}
/** @return ?string[] */
function targets(T $t, string $c): ?array { $cs = $t->concreteOf($c); if ($cs === null) { return null; } return \array_values(\array_filter($cs, fn(string $x): bool => $x !== '')); }
$tg = targets(new T(), 'B');
var_dump($tg !== [], $tg === null);
