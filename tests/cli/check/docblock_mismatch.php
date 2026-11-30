<?php
final class Res { public function __construct(public string $n) {} }
final class Bag
{
    /** @var array<string, Res> */
    private array $items = [];
    public function add(Res $r): void { $this->items[$r->n] = $r; }
    /** @return array<string, int> */
    public function sizes(): array { return array_values(array_map(fn(Res $r): int => strlen($r->n), $this->items)); }
    /** @return Res[] */
    public function all(): array { return array_values($this->items); }
    /** @param array<string, Res> $items */
    public function set(array $items): void { $this->items = $items; }
}
$a = new Bag();
$a->add(new Res('x'));
$b = new Bag();
$b->set($a->all());
foreach ($a->sizes() as $k => $v) { echo $k, '=', $v, "\n"; }
