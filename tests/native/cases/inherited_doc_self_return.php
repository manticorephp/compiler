<?php
// an override without a docblock inherits the interface's `@return self[]`: `self` is the interface, not the override
interface Node {
    public function name(): string;
    /** @return self[] */
    public function all(): array;
}
class Leaf implements Node {
    public function __construct(private string $n) {}
    public function name(): string { return 'leaf:' . $this->n; }
    public function all(): array { return []; }
}
class Branch implements Node {
    /** @var Node[] */
    private array $kids = [];
    public function add(Node $k): void { $this->kids[] = $k; }
    public function name(): string { return 'branch'; }
    public function all(): array { return $this->kids; }
}
function walk(Node $n, bool $compound): void {
    $nodes = $compound ? $n->all() : [$n];
    foreach ($nodes as $c) {
        echo $c->name(), "\n";
    }
}
$b = new Branch;
$b->add(new Branch);
$b->add(new Leaf('x'));
walk($b, true);
walk(new Leaf('y'), false);
