<?php

namespace Crash;

class Deep
{
    public function go(callable $f, int $n): int
    {
        if ($n > 0) {
            return $this->go($f, $n - 1) + 1;
        }
        return $f($n) + 1;
    }
}

function run(callable $f): int
{
    $d = new Deep();
    return $d->go($f, 2);
}

function inner(int $p): int
{
    return \peek_i32($p, 0);
}

function boom(int $n): int
{
    $x = inner($n);
    return $x + 1;
}
