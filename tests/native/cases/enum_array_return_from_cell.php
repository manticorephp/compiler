<?php
enum S: string { case A = 'a'; case B = 'b'; }
final class Reg {
    /** @var array<string, mixed> */
    private array $m = [];
    public function put(string $k, mixed $v): void { $this->m[$k] = $v; }
    /** @return list<S> */
    public function get(string $k): array { return $this->m[$k] ?? []; }
}
$r = new Reg;
$r->put('x', [S::A, S::B]);
foreach ($r->get('x') as $c) { echo $c->name, "\n"; }
echo count($r->get('none')), "\n";
