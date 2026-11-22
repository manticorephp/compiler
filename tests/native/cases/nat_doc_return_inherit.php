<?php
namespace Mir;
abstract class Node {
    public function __construct(public string $tag) {}
    /** @return Node[] */
    abstract public function children(): array;
}
final class Leaf extends Node {
    public function children(): array { return []; }
}
final class Pair extends Node {
    public function __construct(public Node $l, public Node $r) { parent::__construct('pair'); }
    public function children(): array { $o = []; foreach ([$this->l, $this->r] as $x) { if ($x !== null) { $o = \array_merge($o, [$x]); } } return $o; }
    public function tags(): string { $s = ''; foreach ($this->children() as $c) { $s .= $c->tag; } return $s; }
}
function walk(Node $n, int $d): void {
    echo \str_repeat(' ', $d), $n->tag, "\n";
    foreach ($n->children() as $c) { walk($c, $d + 1); }
}
function firstOf(Pair $p): string { $k = $p->children(); return $k[0]->tag . \count($k); }
$p = new Pair(new Leaf('a'), new Pair(new Leaf('b'), new Leaf('c')));
walk($p, 0);
echo $p->tags(), ' ', firstOf($p), "\n";
