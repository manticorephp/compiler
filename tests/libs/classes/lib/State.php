<?php

namespace Acme;

/** Static cells and property layout / defaults an application must see as the library does. */
class Registry
{
    public static int $hits = 5;
    public static string $tag = 'lib';
    public static float $ratio = 1.5;
    public static bool $on = true;
    public static int $unset;
    public static ?int $maybe = null;
    public static $loose;
    public static array $names = [];

    public static function touch(string $n): void
    {
        self::$hits = self::$hits + 1;
        self::$names[] = $n;
    }
}

class SubRegistry extends Registry
{
}

class Mixed_
{
    public string $first = 'a';
    public int $second = 2;

    public function __construct(public int $third = 3, public string $fourth = 'd')
    {
    }

    public string $fifth = 'e';

    public function dump(): string
    {
        return $this->first . $this->second . $this->third . $this->fourth . $this->fifth;
    }
}

class Defaults
{
    public const DEF = 'const';
    public int $n = 41;
    public float $f = 2.5;
    public bool $b = true;
    public ?string $nothing = null;
    public string $s = self::DEF . '-x';
    public array $list = [1, 2, 3];
    public Color $color = Color::Green;
    public $untyped = 9;
    protected int $guard = 13;
    private int $secret = 99;

    public function show(): string
    {
        return $this->n . ' ' . $this->f . ' ' . ($this->b ? 't' : 'f') . ' ' . var_export($this->nothing, true)
            . ' ' . $this->s . ' ' . implode(',', $this->list) . ' ' . $this->color->value
            . ' ' . $this->untyped . ' ' . $this->guard . ' ' . $this->secret;
    }
}

class MoreDefaults extends Defaults
{
    public int $more = 100;
}
