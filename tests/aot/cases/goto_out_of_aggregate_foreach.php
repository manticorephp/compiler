<?php
// goto out of a foreach over an IteratorAggregate (ControllerAttributesListener's swap loop)
final class Bag implements IteratorAggregate {
    public function __construct(private array $items) {}
    public function getIterator(): Iterator { return new ArrayIterator($this->items); }
}
function run(Bag $attributes, int $budget): string {
    $out = '';
    dispatch:
    foreach ($attributes as $a) {
        $out .= $a;
        if ($a === 'swap' && --$budget >= 0) {
            $attributes = new Bag(['x', 'y']);
            goto dispatch;
        }
    }
    return $out;
}
echo run(new Bag(['a', 'swap', 'b']), 1), "\n";
