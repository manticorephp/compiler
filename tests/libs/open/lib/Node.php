<?php

namespace Base;

interface Named
{
    public function name(): string;
}

abstract class Node implements Named
{
    protected ?Node $next = null;
    protected int $weight = 1;
    public string $label = 'node';
    public static int $made = 0;
    protected static array $log = [];

    public function __construct(string $label = 'node')
    {
        $this->label = $label;
        self::$made++;
        self::$log[] = $label;
    }

    /** An abstract method the program implements. */
    abstract protected function cost(int $n): int;

    public function name(): string
    {
        return 'Node(' . $this->label . ')';
    }

    /** Calls what a subclass overrides, public, protected and abstract. */
    public function describe(): string
    {
        return $this->name() . ':' . $this->cost(2) . ':' . $this->secret() . ':' . $this->hook();
    }

    private function secret(): string
    {
        return 'base-secret';
    }

    protected function hook(): string
    {
        return 'base-hook';
    }

    final public function append(Node $n): static
    {
        $this->next = $n;
        return $this;
    }

    public function total(): int
    {
        $sum = 0;
        for ($n = $this; $n !== null; $n = $n->next) {
            $sum += $n->cost($n->weight);
        }
        return $sum;
    }

    public static function log(): string
    {
        return implode(',', self::$log);
    }

    public function __toString(): string
    {
        return '<' . $this->name() . '>';
    }
}

class Leaf extends Node
{
    protected function cost(int $n): int
    {
        return $n;
    }
}

final class Sealed extends Leaf
{
    public int $n = 5;

    public function name(): string
    {
        return 'Sealed' . $this->n;
    }

    public function twice(): string
    {
        return $this->name() . $this->name();
    }
}

class BaseError extends \RuntimeException
{
    public function __construct(string $m, private string $extra = 'x')
    {
        parent::__construct($m, 7);
    }

    public function extra(): string
    {
        return $this->extra;
    }
}
