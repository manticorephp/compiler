<?php

namespace Base;

const UNIT = 'cm';

interface Sized
{
    public function size(): int;
}

abstract class Shape implements Sized
{
    protected int $n = 1;
    public ?Shape $next = null;
    /** @var string[] */
    protected array $tags = [];
    protected static int $made = 0;

    public function __construct(public string $name)
    {
        self::$made++;
    }

    public function tag(string $t): static
    {
        $this->tags[] = $t;
        return $this;
    }

    public function show(): string
    {
        return $this->name . ' ' . $this->size() . UNIT . ' [' . \implode(',', $this->tags) . ']';
    }

    public static function made(): int
    {
        return self::$made;
    }

    public static function make(string $name): static
    {
        return new static($name);
    }
}

final class Point extends Shape
{
    public function size(): int
    {
        return 0;
    }
}

enum Side: string
{
    case Left = 'l';
    case Right = 'r';

    public function flip(): self
    {
        return $this === self::Left ? self::Right : self::Left;
    }
}

class Fault extends \RuntimeException {}

/** @param Sized[] $all */
function total(array $all): int
{
    $s = 0;
    foreach ($all as $x) {
        $s += $x->size();
    }
    return $s;
}

function check(int $n, string $what = 'value'): int
{
    if ($n < 0) {
        throw new Fault($what . ' below zero');
    }
    return $n;
}

/** @return callable(int): int */
function adder(int $by): \Closure
{
    return static fn(int $x): int => $x + $by;
}
