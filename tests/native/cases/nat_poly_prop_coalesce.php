<?php
abstract class Node { public int $kind = 0; }
final class Call extends Node { /** @param Node[] $args */ public function __construct(public array $args) {} }
final class Lit extends Node { public function __construct(public int $v) {} }
function nargs(Node $n): int { $a = $n->args ?? []; return count($a); }
echo nargs(new Call([new Lit(1)])), nargs(new Lit(3)), "
";
