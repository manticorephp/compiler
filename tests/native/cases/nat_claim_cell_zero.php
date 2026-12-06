<?php
// A `0.0` in a CELL-stamped buffer is a float like any other: a docblock int claim checked at entry of a floored param rejects it (#776 removed the raw words such a buffer used to hide).
// Hand-written expected: php does not check docblocks.
final class Rows
{
    /** @param int[] $xs */
    public function sum(array $xs): int { $t = 0; foreach ($xs as $x) { $t += $x; } return $t; }
}
function attempt(callable $f): void
{
    try { echo $f(), "\n"; } catch (\TypeError $e) { echo 'TypeError: ', $e->getMessage(), "\n"; }
}
$r = new Rows();
$a = [1, 'x'];
$a[1] = 0.0;
$b = [1, 'x'];
$b[1] = 2.5;
attempt(fn () => $r->sum([1, 2]));
attempt(fn () => $r->sum($a));
attempt(fn () => $r->sum($b));
