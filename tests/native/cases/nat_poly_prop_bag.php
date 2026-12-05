<?php
#[\AllowDynamicProperties]
abstract class Node { public int $kind = 0; }
#[\AllowDynamicProperties]
final class Inv extends Node {}
final class Lit extends Node { public function __construct(public int $v, public ?Node $next = null) {} }
function v(Node $n): int { return $n->v; }
function nx(Node $n): ?Node { return $n->next; }
$i = new Inv(); $i->v = 9; $i->next = new Lit(1);
$l = new Lit(4, $i);
echo v($l), v($i), get_class(nx($l)), get_class(nx($i)), "\n";
final class Named extends Node { public function __construct(public string $name) {} }
function nm(Node $n): string { return $n->name; }
$i->name = "dyn";
echo nm(new Named("st")), nm($i), "\n";
