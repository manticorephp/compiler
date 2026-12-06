<?php
abstract class Node {
    /** @return Node[] */
    abstract public function kids(): array;
}
final class Leaf extends Node { public function __construct(public int $v) {} public function kids(): array { return []; } }
final class Call extends Node {
    public array $args;
    public function __construct(Node ...$a) { $this->args = $a; }
    public function kids(): array { return $this->args; }
}
final class Pair extends Node {
    public function __construct(public Node $l, public Node $r) {}
    public function kids(): array { return [$this->l, $this->r]; }
}
final class W {
    public bool $quiet = false;
    public function count(Node $n): int {
        $args = $n instanceof Call ? $n->args : $n->kids();
        $f = $this->quiet ? fn(): int => 0 : null;
        $s = \count($args) + ($f === null ? 0 : $f());
        foreach ($args as $a) { $s += $this->count($a); }
        return $s;
    }
}
$w = new W();
$t = new Pair(new Call(new Leaf(1), new Leaf(2)), new Pair(new Leaf(3), new Leaf(4)));
echo $w->count($t), "\n";
$w->quiet = true;
$m0 = 0;
for ($i = 0; $i < 20000; $i++) { $r = $w->count($t); if ($i === 100) { $m0 = memory_get_peak_usage(); } }
echo $r, ' ', memory_get_peak_usage() - $m0 < 1000000 ? "flat\n" : "grows\n";
