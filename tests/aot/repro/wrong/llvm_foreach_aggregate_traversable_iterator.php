<?php
// LLVM: foreach over an IteratorAggregate whose getIterator() is typed Traversable walks the wrong iterator (nested aggregates, generators).
// issue: #860
class HS implements IteratorAggregate {
    /** @var array<string, string> */
    private array $h = ['a' => 'A', 'b' => 'B', 'c' => 'C'];
    public function getIterator(): \Traversable { return new ArrayIterator($this->h); }
}
class G implements IteratorAggregate {
    public function getIterator(): \Traversable { yield 'g' => 'G'; yield 'h' => 'H'; }
}
class Nest implements IteratorAggregate {
    public function getIterator(): \Traversable { return new ArrayObject(['x' => 1, 'y' => 2]); }
}
function firstOf(IteratorAggregate $a): string { foreach ($a as $k => $v) { return $k . '=' . $v; } return '-'; }
$ao = new ArrayObject([1, 2]);
foreach ((new HS) as $k => $v) { if ($k === 'c') { break; } echo $k, $v, "\n"; }
foreach ((new G) as $k => $v) { echo $k, $v, "\n"; }
foreach ((new Nest) as $k => $v) { echo $k, $v, "\n"; }
foreach ($ao as $k => $v) { echo $k, $v, "\n"; }
foreach ([new HS, new G] as $o) { foreach ($o as $k => $v) { if ($k === 'b') { continue 2; } echo $k; } echo "|"; }
echo "\n", firstOf(new HS), ' ', firstOf(new G), ' ', firstOf(new Nest), "\n";
