<?php
// foreach over a value typed Traversable: an IteratorAggregate is unwrapped through getIterator() at run time
class Sortable implements IteratorAggregate {
    public function __construct(private Traversable $it) {}
    public function getIterator(): Generator { foreach ($this->it as $k => $v) { yield $k => $v * 10; } }
}
class Bag implements IteratorAggregate {
    public function getIterator(): Iterator { return new ArrayIterator(['p' => 1, 'q' => 2]); }
}
foreach (new Sortable(new ArrayIterator(['x' => 1, 'y' => 2])) as $k => $v) { echo "$k=$v\n"; }
foreach (new Sortable(new Bag()) as $k => $v) { echo "$k=$v\n"; }
foreach (new Sortable(new Sortable(new Bag())) as $k => $v) { echo "$k=$v\n"; }
