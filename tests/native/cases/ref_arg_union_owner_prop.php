<?php
abstract class AP { public array $pipes = []; }
final class UP extends AP {}
final class WP extends AP {}
final class Proc {
    private WP|UP $p;
    public function __construct(bool $w) { $this->p = $w ? new WP() : new UP(); }
    public function start(): void { fill($this->p->pipes); }
    public function dump(): void { var_dump($this->p->pipes); }
}
function fill(array &$out): void { $out = [1, 'a']; }
foreach ([false, true] as $w) { $x = new Proc($w); $x->start(); $x->dump(); }
