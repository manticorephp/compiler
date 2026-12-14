<?php
interface CM { public function n(): string; }
class A implements CM {
    /** @var array<string, int[]> */
    public array $table = ['x' => [1]];
    public function n(): string { return 'A'; }
}
class B implements CM {
    /** @var array<string, int[]> */
    public array $table = [];
    public function n(): string { return 'B'; }
}
function put(CM $m, string $k): void { $m->table[$k] = [5]; $m->table['l'][] = 7; unset($m->table['x']); }
$a = new A; $b = new B; put($a, 'k'); put($b, 'q');
echo json_encode($a->table), json_encode($b->table), "\n";
