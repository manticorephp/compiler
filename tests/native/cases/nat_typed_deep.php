<?php
// @nbe-check
final class X {
    /** @var array<int, int[]> */
    public array $byLine = [];
    /** @param array<string, array<string, bool>> $m */
    public function take(array $m): int { $n = 0; foreach ($m as $k => $v) { foreach ($v as $kk => $b) { $n += $b ? 1 : 0; } } return $n; }
}
function pset2(X $t, mixed $v): void { $t->byLine = $v; }
$x = new X(); pset2($x, [3 => [1, 2], 5 => []]); echo count($x->byLine[3]), $x->byLine[3][1] + 1, count($x->byLine[5]), "\n";
$m = 'take';
echo $x->$m(['a' => ['p' => true, 'q' => false], 'b' => ['r' => true]]), "\n";
echo call_user_func([$x, 'take'], ['z' => ['y' => true]]), "\n";
try { pset2($x, [1 => ['s']]); echo "no\n"; } catch (\TypeError $e) { echo "TE\n"; }
