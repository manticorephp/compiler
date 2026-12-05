<?php
// A ternary of a closure literal and a first-class callable is a cell, not `unknown` (symfony Finder SortableIterator).
final class Sorter {
    private \Closure|int $sort;
    public function __construct(int|callable $sort, bool $reverseOrder = false)
    {
        $order = $reverseOrder ? -1 : 1;
        if (1 === $sort) {
            $this->sort = static fn (string $a, string $b) => $order * strcmp($a, $b);
        } elseif (0 === $sort) {
            $this->sort = $order;
        } elseif (\is_callable($sort)) {
            $this->sort = $reverseOrder ? static fn (string $a, string $b) => -$sort($a, $b) : $sort(...);
        } else {
            throw new \InvalidArgumentException('bad');
        }
    }
    public function sort(array $xs): array { if (\is_int($this->sort)) { return $xs; } usort($xs, $this->sort); return $xs; }
}
echo implode(',', (new Sorter(1))->sort(['b', 'a', 'c'])), ' ';
echo implode(',', (new Sorter(fn ($a, $b) => strcmp($a, $b), true))->sort(['b', 'a', 'c'])), ' ';
echo implode(',', (new Sorter('strcmp'))->sort(['b', 'a', 'c'])), ' ';
echo implode(',', (new Sorter(0))->sort(['b', 'a', 'c'])), "\n";
