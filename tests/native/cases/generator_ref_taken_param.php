<?php
// a generator's by-value parameter a dynamic call may take by reference (a callable of the program binds `&$z`)

function filt(iterable $iterable, callable $predicate): \Generator
{
    foreach ($iterable as $k => $v) {
        if ($predicate($v, $k, $iterable)) {
            yield $k => $v;
        }
    }
}

function walk(array $items, callable $each): \Generator
{
    foreach ($items as $i => $item) {
        $each($item, $i, $items);
        yield $i => count($items);
    }
}

foreach (filt([1, 2, 3, 4], fn($v, $k, $it) => $v % 2 === 0 && count($it) === 4) as $k => $v) {
    echo "$k=$v\n";
}
foreach (walk(['a', 'b'], function ($x, $i, array $all) { return true; }) as $k => $n) {
    echo "$k:$n\n";
}

// the only by-reference callable of the program: a dynamic call can reach it at argument 3
$fns = ['bump' => function ($x, $y, &$z) { $z[] = $x; return true; }];
$q = [9, 8];
$f = $fns['bump'];
$f(1, 2, $q);
echo count($q), "\n";
