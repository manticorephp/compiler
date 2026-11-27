<?php
// int|float values kept unboxed (docs/design/numeric-union.md): `/`, `+ - *`, unary `-`, compares, locals.

function ops(int $a, int $b): void
{
    $q = $a / $b;
    var_dump($q, $q / 2, -$q, $q * 2, $q + 0.5, $q - PHP_INT_MAX, $q < 3, $q == 3.5, $q === 3, $q === 3.0, $q !== 4, $q != 3.5, $q >= 8, 1.0 / $q);
    var_dump(($q * 2) / ($q + 1), $q / $q, $a / $b / 2);
}

ops(16, 2);
ops(7, 2);
ops(PHP_INT_MIN, -1);
ops(PHP_INT_MAX, 1);
ops(-7, 2);
ops(-3, -2);

function zero(int $a): void
{
    $q = $a / 2;
    try { var_dump($q / 0); } catch (DivisionByZeroError $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
    try { var_dump(1 / ($q - $q)); } catch (DivisionByZeroError $e) { echo $e->getMessage(), "\n"; }
    try { var_dump(1 / (0.0 * $q)); } catch (DivisionByZeroError $e) { echo $e->getMessage(), "\n"; }
    try { var_dump(1 / (-0.0 * $q)); } catch (DivisionByZeroError $e) { echo $e->getMessage(), "\n"; }
}

zero(3);
zero(4);

function big(int $a, int $b): void
{
    $q = $a / $b;
    $big = $q * 4611686018427387904;
    var_dump($big, $big + 1, $q * $q * $q * $q, -(PHP_INT_MIN / $b), $big < PHP_INT_MAX);
}

big(4, 2);
big(3, 2);
big(-4, 2);

// locals: a loop-carried int|float, reassigned int / float, compared, read as a float
/** @return mixed[] */
function loop(int $n): array
{
    $s = 0.0;
    $acc = 0;
    $hits = 0;
    for ($i = 1; $i <= $n; $i++) {
        $q = $i / ($i % 4 + 1);
        $r = $q * 3 - $i;
        if ($r > 10) { $s += $r; } else { $s -= $q; }
        $acc = $acc + $q;
        if ($q == 2) { $hits = $hits + 1; }
        $q = 0.25;
        $s += $q;
    }
    return [$s, $acc, $hits];
}

var_dump(loop(40));

// a local that escapes stays a cell; the pair path must still box it right
/** @return mixed[] */
function escape(int $a, int $b): array
{
    $q = $a / $b;
    $w = $q + 1;
    $f = fn () => $w * 2;
    return [$q, $w, $f(), "$q", json_encode($w)];
}

var_dump(escape(9, 3), escape(9, 2));

echo json_encode([7 / 2, 8 / 2, (8 / 2) / 2, -(8 / 2)]), "\n";
printf("%d %.3f %s\n", 9 / 3, 10 / 4, 10 / 4);
