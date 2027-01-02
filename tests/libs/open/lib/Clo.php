<?php

namespace Base;

class Emitter
{
    /** @var array<string, \Closure> */
    private array $on = [];
    private int $fired = 0;

    public function on(string $e, \Closure $f): void
    {
        $this->on[$e] = $f;
    }

    public function fire(string $e, mixed ...$args): mixed
    {
        $f = $this->on[$e] ?? null;
        if ($f === null) {
            return null;
        }
        $this->fired++;
        return $f($args[0] ?? null, $args[1] ?? null);
    }

    public function counter(): \Closure
    {
        return fn(): int => ++$this->fired;
    }
}

function adder(int $by): \Closure
{
    return function (int $x) use ($by): int {
        return $x + $by;
    };
}

function byref(): \Closure
{
    $calls = 0;
    return function (int &$x) use (&$calls): int {
        $x *= 2;
        return ++$calls;
    };
}

function apply(callable $f, int $x): mixed
{
    return $f($x);
}

function applyRef(callable $f, int $x): int
{
    $f($x);
    return $x;
}

/** @return int[] */
function sorted(array $a, callable $cmp): array
{
    \usort($a, $cmp);
    return $a;
}

function mapped(array $a): array
{
    return \array_map(static fn(int $x): int => $x * $x, $a);
}
