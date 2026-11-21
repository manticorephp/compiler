<?php
// foreach over a value typed by an interface that only extends Traversable: Iterator or IteratorAggregate at run time.
interface Coll extends Traversable {}
class Agg implements IteratorAggregate, Coll { public function getIterator(): Iterator { return new ArrayIterator(['a' => 1, 'b' => 2]); } }
class It implements Iterator, Coll {
    private int $i = 0;
    public function current(): mixed { return $this->i * 10; }
    public function key(): mixed { return "k{$this->i}"; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < 3; }
}
function walk(Coll $c): void { foreach ($c as $k => $v) { echo "$k=$v "; } echo "\n"; }
walk(new Agg);
walk(new It);
