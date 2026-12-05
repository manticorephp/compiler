<?php
abstract class Node { public const K_LEAF = 1; public const K_PAIR = 2; public int $kind = 0; }
final class Leaf extends Node { public function __construct(public int $v) { $this->kind = self::K_LEAF; } }
final class Pair extends Node { public function __construct(public Node $a, public Node $b) { $this->kind = self::K_PAIR; } }
function sum(Node $n): int {
    if ($n->kind === Node::K_LEAF) { return $n->v; }
    return sum($n->a) + sum($n->b);
}
echo sum(new Pair(new Leaf(2), new Pair(new Leaf(3), new Leaf(4)))), "\n";
function vn(Node $n): ?int { return $n->v ?? null; }
echo vn(new Leaf(7)), "|", var_export(vn(new Pair(new Leaf(1), new Leaf(2))), true), "\n";
final class Odd extends Node { public function __construct() { $this->kind = 1; } }
try { echo sum(new Odd()); } catch (\Throwable $e) { echo "caught\n"; }
function nv(?Pair $p): ?int { return $p?->a->kind ?? null; }
echo var_export(nv(null), true), nv(new Pair(new Leaf(1), new Leaf(2))), "\n";
function setv(Node $n, int $x): void { $n->v = $x; }
$l = new Leaf(1); setv($l, 5); echo $l->v, isset($l->v) ? "y" : "n", "\n";
