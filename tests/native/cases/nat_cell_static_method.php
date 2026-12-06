<?php
abstract class Node { /** @return Node[] */ abstract public function children(): array; }
final class Walk { /** @return Node[] */ public static function children(Node $n): array { return $n->children(); } }
final class Leaf extends Node { public function children(): array { return []; } }
final class Pair extends Node { public function __construct(public Node $a, public Node $b) {} public function children(): array { return [$this->a, $this->b]; } }
function cnt(mixed $n): int { $c = 1; foreach ($n->children() as $ch) { $c += cnt($ch); } return $c; }
echo cnt(new Pair(new Leaf(), new Pair(new Leaf(), new Leaf()))), count(Walk::children(new Leaf())), "\n";
try { cnt(new Walk()); } catch (\ArgumentCountError $e) { echo "ACE\n"; }
final class H { public static function call(string $s): string { return "H:" . $s; } }
final class I { public function call(string $s): string { return "I:" . $s; } }
function cc(mixed $o): string { return $o->call('x'); }
echo cc(new H()), cc(new I()), "\n";
