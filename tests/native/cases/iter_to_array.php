<?php
// iterator_to_array / iterator_count natively (no generator arm): the prelude ArrayIterator (its cell-property
// element writes and unsets), ArrayObject, an IteratorAggregate, a user Iterator, preserve_keys false.
final class Range implements Iterator
{
    private int $i = 0;
    public function __construct(private int $n) {}
    public function current(): mixed { return $this->i * 10; }
    public function key(): mixed { return "k" . $this->i; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < $this->n; }
}
final class Agg implements IteratorAggregate
{
    public function getIterator(): Iterator { return new ArrayIterator(['x' => 'a', 'y' => 'b']); }
}
$it = new ArrayIterator(['a' => 1, 'b' => 2, 'c' => 3]);
print_r(iterator_to_array($it));
print_r(iterator_to_array($it, false));
echo iterator_count($it), "\n";
$it['d'] = 4;
unset($it['a']);
print_r(iterator_to_array($it));
print_r(iterator_to_array(new Range(3)));
print_r(iterator_to_array(new Range(2), false));
print_r(iterator_to_array(new Agg()));
echo iterator_count(new Agg()), " ", iterator_count(new Range(5)), "\n";
$ao = new ArrayObject([5, 6]);
print_r(iterator_to_array($ao));
foreach (new ArrayIterator([10, 20]) as $k => $v) {
    echo "$k=$v\n";
}
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += count(iterator_to_array(new ArrayIterator([$i])));
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $a = iterator_to_array(new ArrayIterator(["s" . $i, $i]));
    $n += count($a) + iterator_count(new Range(2));
}
echo $n, "\n";
echo memory_get_peak_usage() - $before < 2000000 ? "flat\n" : "leak\n";
