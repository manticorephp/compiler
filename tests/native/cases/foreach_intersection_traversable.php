<?php
interface Sel { public function matching(int $n): array; }
interface Coll extends IteratorAggregate, Countable { public function clear(): void; }
final class AC implements Coll, Sel {
    private array $elements = [];
    protected int $hidden = 1;
    public function __construct(array $e) { $this->elements = $e; }
    public function getIterator(): Traversable { return new ArrayIterator($this->elements); }
    public function count(): int { return count($this->elements); }
    public function clear(): void { $this->elements = []; }
    public function matching(int $n): array { return array_slice($this->elements, 0, $n); }
}
final class PC {
    private mixed $collection;
    public function __construct(Coll&Sel $c) { $this->collection = $c; }
    public function unwrap(): Sel&Coll { return $this->collection; }
    public function dump(): string {
        $o = '';
        foreach ($this->unwrap() as $k => $element) { $o .= $k . '=' . $element . ','; }
        $this->unwrap()->clear();
        return $o . count($this->unwrap());
    }
}
echo (new PC(new AC(['a', 'b', 'c'])))->dump(), "\n";
