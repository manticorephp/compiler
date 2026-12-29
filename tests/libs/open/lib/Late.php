<?php

namespace Base;

/** The called class is the program's. */
abstract class Model
{
    public const TABLE = 'none';
    protected static int $built = 0;
    protected static array $seen = [];
    /** @var array<int, mixed> */
    protected array $data = [];

    final public function __construct(mixed ...$data)
    {
        $this->data = $data;
        static::$built++;
        static::$seen[static::class] = \count($data);
    }

    public static function create(mixed ...$data): static
    {
        return new static(...$data);
    }

    /** Asks through `self::` alone. */
    public static function pair(): string
    {
        return self::create(1)->line() . '+' . self::create(1, 2)->line();
    }

    public static function table(): string
    {
        return static::prefix(1, suffix: '!') . static::TABLE . ' ' . static::class . ' ' . \get_called_class();
    }

    protected static function prefix(int $n, string $sep = '_', string $suffix = ''): string
    {
        return $n . $sep . $suffix;
    }

    public function line(): string
    {
        return static::TABLE . '(' . \implode(',', $this->data) . ')' . static::hook($this);
    }

    protected static function hook(Model $m): string
    {
        return '';
    }

    public function copy(): static
    {
        $f = fn(): static => new static(...$this->data);
        return $f();
    }

    /** @return string[] */
    public static function many(int $n): array
    {
        $make = function (int $i) use ($n): string {
            return (new static($i, $n))->line();
        };
        $name = static fn(): string => static::class;
        $out = [$name()];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $make($i);
        }
        return $out;
    }

    public static function stats(): string
    {
        return static::$built . ' ' . \json_encode(static::$seen);
    }

    public static function is(object $o): bool
    {
        return $o instanceof static;
    }
}

final class Plain extends Model
{
    public const TABLE = 'plain';

    public static function both(): string
    {
        return static::table() . ' ' . parent::create(5)->line();
    }
}
