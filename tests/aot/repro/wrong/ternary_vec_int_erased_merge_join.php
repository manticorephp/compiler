<?php
// A ternary of an int[] and an erased array_merge() result types vec[unknown]; a later join with int[] then reads its cells as raw ints.
// issue: #753
/** @param int[] $ints */
function pick(bool $c, bool $d, array $ints): void
{
    $merged = $c ? [10, 9] : array_merge([9, 10], [1, 0]);
    $pool = $d ? $ints : $merged;
    echo implode(',', $pool), "\n";
}
pick(false, false, [19, 20]);
pick(false, true, [19, 20]);
// Nine more element kinds push array_merge past the specialization cap, so the call above stays erased.
echo count(array_merge(['a'], ['b'])), count(array_merge([1.5], [2.5])), count(array_merge([true], [false])),
    count(array_merge([[1]], [[2]])), count(array_merge([['a']], [['b']])), count(array_merge(['k' => 1], ['j' => 2])),
    count(array_merge(['k' => 'a'], ['j' => 'b'])), count(array_merge([new stdClass()], [new stdClass()])),
    count(array_merge([null], [null])), "\n";
