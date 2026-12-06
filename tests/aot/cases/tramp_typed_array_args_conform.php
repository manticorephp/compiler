<?php
// Typed by-value array parameters reached both directly and through a dynamic method call / a callable
// array, with arguments whose buffers hold cells (a mixed literal, array_map results).
final class Sum
{
    /** @param int[] $xs */
    public function total(array $xs): int
    {
        $t = 0;
        foreach ($xs as $x) { $t += $x; }
        return $t;
    }

    /** @param array<int, int[]> $rows */
    public function grid(array $rows): string
    {
        $out = [];
        foreach ($rows as $r) { $out[] = \implode('+', $r) . '=' . \array_sum($r); }
        return \implode(' ', $out);
    }

    /** @param string[] $names */
    public static function join(array $names): string
    {
        return \strtoupper(\implode(',', $names));
    }
}

/** @param float[] $fs */
function avg(array $fs): float
{
    return \array_sum($fs) / \count($fs);
}

$s = new Sum();
echo $s->total([1, 2, 3]), ' ', $s->grid([[1, 2], [3, 4]]), ' ', Sum::join(['a', 'b']), ' ', avg([1.5, 2.5]), "\n";
$m = 't' . 'otal';
$g = 'g' . 'rid';
/** @var mixed[] $mixed */
$mixed = [1, '2', 3.0];
$ints = \array_map(fn ($v) => (int)$v, $mixed);
echo $s->$m($ints), "\n";
echo $s->$g([\array_map(fn ($v) => (int)$v, $mixed), [5, 6]]), "\n";
$j = [Sum::class, 'jo' . 'in'];
echo $j(\array_map(fn ($v) => 'n' . $v, $mixed)), "\n";
$f = 'a' . 'vg';
echo $f(\array_map(fn ($v) => (float)$v, $mixed)), "\n";
echo \call_user_func([$s, $m], [10, 20]), "\n";
