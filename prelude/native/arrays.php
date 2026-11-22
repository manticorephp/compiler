<?php

// Native-backend runtime in PHP: `in_array` over a haystack the inline lowering does not take (cell elements, loose
// compares, float needles); LowerArrays routes such a call here. The stdlib's `in_array` body would name the codegen
// builtin it shadows; `array_search` is its plain PHP twin.

/** @param mixed[] $haystack */
function __nat_in_array(mixed $needle, array $haystack, bool $strict = false): bool
{
    return \array_search($needle, $haystack, $strict) !== false;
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

function __nat_array_unshift_ref(array &$array, mixed ...$values): int
{
    return \array_unshift($array, ...$values);
}
