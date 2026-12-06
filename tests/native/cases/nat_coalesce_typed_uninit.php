<?php
// `$n->p ?? null` over an int property only one subclass declares (or one left uninitialized) is php's null, not 0
abstract class Node { public int $kind = 0; }
final class Leaf extends Node { public function __construct(public int $v) {} }
final class Pair extends Node { public function __construct(public Node $a, public Node $b) {} }
final class Late { public int $n; }
function vn(Node $n): ?int { return $n->v ?? null; }
var_dump(vn(new Leaf(7)), vn(new Pair(new Leaf(1), new Leaf(2))));
$l = new Late();
var_dump($l->n ?? null);
$l->n = 0;
var_dump($l->n ?? null);
