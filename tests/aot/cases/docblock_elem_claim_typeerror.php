<?php
// A docblock array element claim is checked on every path: values that break it raise the TypeError (at the site, or
// at entry of a param a cell site floored) on a direct call as on a dynamic one; values that keep it pass unchanged.
// Hand-written expected: php does not check docblocks.
final class Rows
{
    /** @param array<int, int[]> $rows */
    public function width(array $rows): int
    {
        return \count($rows[0]);
    }

    /** @param int[] $xs */
    public static function total(array $xs): int
    {
        $t = 0;
        foreach ($xs as $x) { $t += $x; }
        return $t;
    }
}

/** @param string[] $names */
function shout(array $names): string
{
    return \strtoupper(\implode(',', $names));
}

function attempt(callable $f): void
{
    try {
        echo $f(), "\n";
    } catch (\TypeError $e) {
        echo 'TypeError: ', $e->getMessage(), "\n";
    }
}

/** @return mixed */
function anything(int $n): mixed
{
    return $n > 0 ? [1, 'two'] : [3, 4];
}

$r = new Rows();
$m = 'wid' . 'th';
$keep = [[1, 'two'], [3]];
attempt(fn () => $r->width([[1, 2], [3]]));
attempt(fn () => Rows::total([1, 2, 3]));
attempt(fn () => shout(['a', 'b']));
attempt(fn () => Rows::total(anything(0)));
attempt(fn () => Rows::total(anything(1)));
attempt(fn () => $r->$m($keep));
attempt(fn () => $r->width($keep));
var_dump($keep[0][1]);
attempt(fn () => Rows::total(['x', 'y']));
