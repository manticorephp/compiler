<?php
// foreach over a fresh cell subject: a mixed function's array result and an erased receiver's typed-array property
// (a fresh cellified read), with break, continue and an early return; 20k rounds stay flat.
final class O
{
    /** @param list<int> $xs */
    public function __construct(public readonly array $xs) {}
}
function mk(int $n): mixed
{
    return $n % 2 ? [$n, $n + 1, $n + 2] : ['a' => $n];
}
/** @param mixed[] $os */
function walk(array $os): int
{
    $s = 0;
    foreach ($os as $o) {
        foreach ($o->xs as $i => $x) {
            if ($i === 2) {
                break;
            }
            $s += $x;
        }
    }
    return $s;
}
function first(mixed $o): int
{
    foreach ($o->xs as $x) {
        if ($x > 5) {
            return $x;
        }
    }
    return -1;
}
$os = [new O([1, 2, 3]), new O([4, 5, 6, 7])];
$os[] = 'x';
array_pop($os);
echo walk($os), ' ', first($os[1]), ' ', first($os[0]), "\n";
foreach (mk(3) as $k => $v) {
    echo $k, '=', $v, ' ';
}
foreach (mk(4) as $k => $v) {
    echo $k, '=', $v, "\n";
}
$n = 0;
$m0 = memory_get_peak_usage();
for ($r = 0; $r < 20000; $r++) {
    $n += walk($os) + first($os[1]);
    foreach (mk($r) as $v) {
        $n += $v;
    }
}
echo $n, "\n", memory_get_peak_usage() - $m0 < 2000000 ? "flat\n" : "leak\n";
