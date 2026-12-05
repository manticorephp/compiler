<?php
// `yield from`: arrays (literal and in a variable), generators (their keys, their return value as the expression),
// a generator already advanced (goes on from where it is), Iterator and IteratorAggregate objects.
function inner() { $x = yield 1; echo "inner got ", var_export($x, true), "\n"; yield 2; return "ret"; }
function outer() {
    yield 0;
    yield from [10, 20];
    $arr = ['a' => 'x', 'b' => 'y'];
    yield from $arr;
    $r = yield from inner();
    echo "r=$r\n";
    yield 3;
    return "outer";
}
foreach (outer() as $k => $v) { echo var_export($k, true), " => $v\n"; }
$o = outer();
foreach ($o as $v) {}
echo $o->getReturn(), "\n";
function count3() { yield 1; yield 2; yield 3; }
function resume_from(Generator $g) { yield from $g; }
$c = count3();
$c->next();
foreach (resume_from($c) as $k => $v) { echo "$k: $v\n"; }
class It implements Iterator {
    private int $i = 0;
    private array $a;
    public function __construct(array $a) { $this->a = $a; }
    public function current(): mixed { return $this->a[$this->i]; }
    public function key(): mixed { return "k" . $this->i; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < count($this->a); }
}
class Agg implements IteratorAggregate {
    public function getIterator(): Iterator { return new It(["p", "q"]); }
}
function objs() { yield from new It(["s", "t"]); yield from new Agg(); }
foreach (objs() as $k => $v) { echo "$k => $v\n"; }
function chain(int $n) { if ($n > 0) { yield $n; yield from chain($n - 1); } }
foreach (chain(3) as $v) { echo $v; }
echo "\n";
