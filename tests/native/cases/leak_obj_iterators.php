<?php
// Iterator values / keys (fresh strings), aggregate iterators, ArrayAccess reads held per site, offsetSet / unset:
// all freed in a loop.
class Gen implements Iterator
{
    private int $i = 0;
    public function __construct(private int $n) {}
    public function current(): string { return "v" . $this->i; }
    public function key(): string { return "k" . $this->i; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < $this->n; }
}

class Store implements IteratorAggregate, ArrayAccess, Countable
{
    private array $d = [];
    public function getIterator(): Gen { return new Gen(\count($this->d)); }
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? "none"; }
    public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
    public function count(): int { return \count($this->d); }
}

function pass(int $i): int
{
    $s = new Store();
    $s["a"] = "x" . $i;
    $s["b"] = "y" . $i;
    $n = 0;
    for ($j = 0; $j < 3; $j++) {
        $n += \strlen($s["a"]) + \strlen($s["zz"]);
    }
    unset($s["b"]);
    foreach ($s as $k => $v) {
        $n += \strlen($k . $v);
    }
    return $n + \count($s) + (isset($s["a"]) ? 1 : 0);
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += pass($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 300000; $i++) {
    $n += pass($i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
