<?php
abstract class Node { public function __construct(public string $kind) {} }
final class Call extends Node {
    /** @param Node[] $args */
    public function __construct(public string $fn, public array $args) { parent::__construct('call'); }
}
final class New_ extends Node {
    /** @param Node[] $args */
    public function __construct(public int $pad, public string $cls, public array $args) { parent::__construct('new'); }
}
final class Lit extends Node { public function __construct(public int $v) { parent::__construct('lit'); } }
function wrap(Node $site, int $i): void {
    $arg = $site->args[$i];
    $site->args[$i] = new Lit($arg instanceof Lit ? $arg->v * 10 : -1);
}
$a = new Call('f', [new Lit(1), new Lit(2)]);
$b = new New_(0, 'C', [new Lit(3)]);
wrap($a, 1);
wrap($b, 0);
foreach ([$a, $b] as $s) { echo $s->kind, ':'; foreach ($s->args as $x) { echo ' ', $x instanceof Lit ? $x->v : '?'; } echo "\n"; }
