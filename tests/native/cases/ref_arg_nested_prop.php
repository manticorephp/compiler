<?php
final class Pipes { public array $pipes = []; public int $n = 0; }
final class Proc {
    private Pipes $p;
    public function __construct() { $this->p = new Pipes(); }
    public function start(): void {
        fill($this->p->pipes);
        bump($this->p->n);
        bump($this->p->n);
    }
    public function dump(): void { var_dump($this->p->pipes, $this->p->n); }
}
function fill(&$out): void { $out = [1, 'a']; }
function bump(int &$n): void { $n++; }
$x = new Proc();
$x->start();
$x->dump();
