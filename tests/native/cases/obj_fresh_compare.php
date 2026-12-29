<?php
// Compares whose operand is a fresh object, or an object against an array; a listener list pruned by `==` on closures stays flat.
class P { public function __construct(public int $x, public string $s = '') {} public static function mk(int $x): P { return new P($x, "s$x"); } public function on(int $n): int { return $n + $this->x; } }
$o = P::mk(1);
$a = [1];
var_dump(new P(2) == new P(2), P::mk(3) == new P(3), P::mk(3) != $o, $o === P::mk(1), new P(1) !== $o, $o > new P(0), $o == $a, $a != $o, $o === $a);
function run(int $n): string
{
    $p = new P(5);
    $same = 0;
    $list = [[$p, 'on']];
    for ($i = 0; $i < $n; $i++) {
        if (P::mk($i) == new P($i, "s$i")) { $same++; }
        if ($p === P::mk($i)) { $same++; }
        $q = new P($i);
        $list[] = $q->on(...);
        foreach ($list as $k => $v) { if ($v == $q->on(...) || $v == $p->on(...)) { unset($list[$k]); } }
    }
    return $same . ' ' . count($list);
}
run(500);
$m = memory_get_peak_usage();
echo run(40000), ' ', memory_get_peak_usage() - $m < 1500000 ? 'flat' : 'grows', "\n";
