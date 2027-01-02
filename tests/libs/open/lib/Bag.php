<?php

namespace Base;

enum Level: int
{
    case Low = 1;
    case High = 9;

    public const DEFAULT = self::Low;

    public static function of(int $n): self
    {
        return self::tryFrom($n) ?? self::DEFAULT;
    }

    public function up(): self
    {
        return match ($this) {
            self::Low => self::High,
            self::High => self::High,
        };
    }
}

enum Kind
{
    case A;
    case B;
}

class Bag
{
    public int $count = 0;
    public float $ratio = 0.5;
    public ?string $note = null;
    public array $items = [];
    public Level $level = Level::Low;
    public ?Bag $peer = null;
    public mixed $any = null;
    public int $late;
    public readonly int $id;

    public function __construct(int $id = 1)
    {
        $this->id = $id;
    }

    public function add(mixed $x): static
    {
        $this->items[] = $x;
        $this->count++;
        return $this;
    }

    public function bump(int &$n): void
    {
        $n += 10;
    }

    /** By reference into its own slots. */
    public function selfBump(): int
    {
        $this->bump($this->count);
        $r = &$this->count;
        $r++;
        return $this->count;
    }

    public function read(): string
    {
        return $this->count . '|' . $this->ratio . '|' . ($this->note ?? 'none') . '|' . implode(',', $this->items) . '|' . $this->level->name;
    }

    public function late(): string
    {
        try {
            return 'late ' . $this->late;
        } catch (\Error $e) {
            return $e->getMessage();
        }
    }

    public function link(Bag $o): void
    {
        $this->peer = $o;
        $o->peer = $this;
    }

    public function same(object $o): bool
    {
        return $o instanceof static;
    }

    public function __clone()
    {
        $this->note = 'cloned';
    }
}

/** What the library does with a value of a class it has never heard of. */
function probe(mixed $v): string
{
    $s = $v instanceof Node ? 'node ' : ($v instanceof Named ? 'named ' : 'other ');
    if ($v instanceof Named) {
        $s .= $v->name();
    }
    return $s . ' ' . \get_debug_type($v);
}

function guard(callable $f): string
{
    try {
        $f();
        return 'fine';
    } catch (BaseError $e) {
        return 'base ' . $e->getMessage() . ' ' . $e->extra() . ' ' . $e->getCode();
    } catch (\Exception $e) {
        return 'other ' . $e::class . ' ' . $e->getMessage();
    } finally {
        Trace::$n++;
    }
}

class Trace
{
    public static int $n = 0;
}

function fail(string $m): never
{
    throw new BaseError($m, 'e');
}

function prop(object $o, int $v): string
{
    $o->size = $v;
    return $o->size . (isset($o->gone) ? 'y' : 'n') . ($o->gone ?? 'dflt');
}
