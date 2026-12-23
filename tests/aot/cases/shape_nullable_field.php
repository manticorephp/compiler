<?php
// A null-able field in a docblock shape: the null arrives as null, not a TypeError.
/** @return array{int[], ?int[]} */
function arrays(bool $e): array { if ($e) { return [[], null]; } return [[1], [2]]; }
/** @return array{int, ?int} */
function ints(bool $e): array { if ($e) { return [0, null]; } return [1, 0]; }
/** @return array{a: bool, b: ?bool} */
function bools(bool $e): array { if ($e) { return ['a' => false, 'b' => null]; } return ['a' => true, 'b' => false]; }
foreach ([true, false] as $e) {
    [$x, $y] = arrays($e);
    var_dump(count($x), $y === null);
    [$i, $j] = ints($e);
    var_dump($i, $j);
    var_dump(bools($e)['b']);
}
