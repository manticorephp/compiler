<?php
// foreach over a fresh Traversable-typed object (an IteratorAggregate getIterator() result) while an ArrayObject exists: the run-time protocol, the subject released after the loop and on return (symfony-console Table).
final class Rows implements \IteratorAggregate {
    public function __construct(private \Closure $gen) {}
    public function getIterator(): \Traversable { return ($this->gen)(); }
}
function build(array $rows): Rows { return new Rows(function () use ($rows) { foreach ($rows as $r) { yield $r; } }); }
function render(array $rows): string
{
    $out = '';
    foreach (build($rows)->getIterator() as $i => $row) { $out .= $i . '=' . $row . ' '; if ($row === 'stop') { return $out . 'early'; } }
    return $out;
}
$ao = new ArrayObject([1, 2]);
echo render(['a', 'b']), '|', render(['x', 'stop', 'y']), '|', count($ao), "\n";
