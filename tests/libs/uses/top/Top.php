<?php

namespace Top;

use Base\{Fault, Point, Shape, Side};
use function Base\{adder, check, total};

class Box extends Shape
{
    private ?Point $corner = null;

    public function __construct(string $name, protected int $w = 2, private int $h = 3)
    {
        parent::__construct($name);
        $this->corner = Point::make($name . '.corner');
    }

    public function size(): int
    {
        return $this->w * $this->h * $this->n;
    }

    public function show(): string
    {
        return '<' . parent::show() . '> ' . $this->corner->tag('c')->show();
    }

    public function chain(Shape $s): Shape
    {
        $this->next = $s;
        $s->name .= '!';
        return $this->next;
    }
}

final class Report
{
    /** @var Shape[] */
    private array $all = [];

    public function add(Shape ...$s): self
    {
        foreach ($s as $x) {
            $this->all[$x->name] = $x;
        }
        return $this;
    }

    public function total(): int
    {
        return total($this->all) + adder(100)(0);
    }

    public function lines(): string
    {
        return \implode("\n", \array_map(fn(Shape $s): string => $s->show(), $this->all));
    }
}

function guarded(int $n): string
{
    try {
        return 'ok ' . check($n);
    } catch (Fault $e) {
        return \get_class($e) . ': ' . $e->getMessage();
    } finally {
        echo '(checked ', $n, ')';
    }
}

function side(Side $s): string
{
    return $s->name . '>' . $s->flip()->value . ' ' . Side::from('l')->name . ' ' . \Base\UNIT;
}
