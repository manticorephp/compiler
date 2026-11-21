<?php

// Native-backend runtime in PHP: `in_array` and one-array `max` / `min` over a haystack the inline lowering does not take (cell elements, loose
// compares, float needles); LowerArrays routes such a call here. The stdlib's `in_array` body would name the codegen
// builtin it shadows; `array_search` is its plain PHP twin.

/** @param mixed[] $haystack */
function __nat_in_array(mixed $needle, array $haystack, bool $strict = false): bool
{
    return \array_search($needle, $haystack, $strict) !== false;
}

/** `max($array)`: the first of the greatest elements (php's compare). @param mixed[] $value */
function __nat_max(array $value): mixed
{
    if (\count($value) === 0) {
        throw new ValueError('max(): Argument #1 ($value) must contain at least one element');
    }
    $first = true;
    $m = null;
    foreach ($value as $v) {
        if ($first || $v > $m) {
            $m = $v;
            $first = false;
        }
    }
    return $m;
}

/** `min($array)`: the first of the smallest elements. @param mixed[] $value */
function __nat_min(array $value): mixed
{
    if (\count($value) === 0) {
        throw new ValueError('min(): Argument #1 ($value) must contain at least one element');
    }
    $first = true;
    $m = null;
    foreach ($value as $v) {
        if ($first || $v < $m) {
            $m = $v;
            $first = false;
        }
    }
    return $m;
}

/** `array_sum($array)` over elements the inline sum does not take (cells, mixed int / float): php's `+` per element. @param mixed[] $array */
function __nat_array_sum(array $array): mixed
{
    $sum = 0;
    foreach ($array as $v) {
        $sum = $sum + $v;
    }
    return $sum;
}

/** `array_shift($c)` / `array_pop($c)` of a cell lvalue (an erased local, element or property): the array taken by reference. */
function __nat_array_shift_ref(array &$array): mixed
{
    return \array_shift($array);
}

function __nat_array_pop_ref(array &$array): mixed
{
    return \array_pop($array);
}
