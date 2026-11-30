<?php
interface Res { public function name(): string; }
final class FileRes implements Res { public function __construct(private string $n) {} public function name(): string { return $this->n; } }
final class Bag
{
    /** @var array<string, Res> */
    private array $resources = [];
    /** @return Res[] */
    public function getResources(): array { return array_values($this->resources); }
    /** @param array<string, Res> $resources */
    public function setResources(array $resources): void { $this->resources = $resources; }
    public function add(Res $r): void { $this->resources[$r->name()] = $r; }
    public function dump(): void { foreach ($this->resources as $k => $r) { echo var_export($k, true), ' => ', $r->name(), "\n"; } }
}
$a = new Bag();
$a->add(new FileRes('x'));
$a->add(new FileRes('y'));
$b = new Bag();
$b->setResources($a->getResources());
$b->dump();
