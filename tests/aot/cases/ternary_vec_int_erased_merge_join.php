<?php
// A ternary of an int[] and an erased (int-keyed vec[cell]) array joins to a CELL element, so a later join with int[] decodes it.
/** @param int[] $ints */
function f(bool $c, bool $d, array $ints, int $k): void
{
    $m = $c ? [10, 9] : array_merge([9, 10], [1, 0]);
    $a = $d ? $ints : $m;
    echo implode(',', $a), "\n";
    $s = $c ? ['x' => 1] : ['s', 't'];
    $b = $d ? $ints : $s;
    foreach ($b as $kk => $v) { echo $kk, '=', $v, ' '; }
    echo "\n";
    $e = $c ? $ints : array_merge(['p'], ['q']);
    $g = $d ? $ints : $e;
    echo implode(',', $g), "\n";
    $n = $ints ?: array_merge([7], [8]);
    echo implode(',', $n), "\n";
    $mm = match ($k) { 1 => $ints, default => array_merge([5], [6]) };
    $h = $d ? $ints : $mm;
    echo implode(',', $h), "\n";
}
f(false, false, [19, 20], 2);
f(true, false, [19, 20], 1);
f(false, true, [], 2);
echo count(array_merge(['a'], ['b'])), count(array_merge([1.5], [2.5])), count(array_merge([true], [false])),
    count(array_merge([[1]], [[2]])), count(array_merge([['a']], [['b']])), count(array_merge(['k' => 1], ['j' => 2])),
    count(array_merge(['k' => 'a'], ['j' => 'b'])), count(array_merge([new stdClass()], [new stdClass()])),
    count(array_merge([null], [null])), "\n";
