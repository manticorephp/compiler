<?php
// `$n->v ?? null` on a base-typed object reads another subclass's slot instead of answering null for a class without `v`
// issue: #803
abstract class Node { public int $kind = 0; }
final class Leaf extends Node { public function __construct(public int $v) {} }
final class Pair extends Node { public function __construct(public Node $a, public Node $b) {} }
function vn(Node $n): ?int { return $n->v ?? null; }
var_dump(vn(new Leaf(7)), vn(new Pair(new Leaf(1), new Leaf(2))));
