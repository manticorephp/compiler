<?php
abstract class Node { public function __construct(public int $kind) {} }
final class Call extends Node {
    /** @param Node[] $args */
    public function __construct(public array $args) { parent::__construct(1); }
}
final class Lit extends Node { public function __construct() { parent::__construct(2); } }
final class Scan {
    /** @param Node[] $args */
    private function width(array $args): int { return \count($args); }
    public function at(Node $n): string {
        $args = null;
        if ($n->kind === 1 && $n instanceof Call) { $args = $n->args; }
        if ($args === null) { return 'none'; }
        return 'w' . $this->width($args);
    }
}
$s = new Scan();
echo $s->at(new Call([new Lit(), new Lit()])), ' ', $s->at(new Call([])), ' ', $s->at(new Lit()), "\n";
