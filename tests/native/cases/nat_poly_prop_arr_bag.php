<?php
abstract class Node { public function __construct(public string $tag) {} }
final class Call extends Node {
    /** @param Node[] $args */
    public function __construct(public array $args) { parent::__construct('call'); }
}
final class Magic extends Node {
    public function __construct() { parent::__construct('magic'); }
    public function __get(string $p): mixed { return $p === 'args' ? [new Call([])] : null; }
}
function width(Node $n): string { $s = ''; foreach ($n->args as $a) { $s .= $a->tag; } return $s . \count($n->args); }
echo width(new Call([new Magic(), new Call([])])), ' ', width(new Magic()), "\n";
