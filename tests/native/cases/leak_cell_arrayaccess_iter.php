<?php
// ArrayAccess and Traversable objects behind mixed values in a loop: offsetGet results held per site, offsetSet of
// fresh strings, isset / ??, foreach over Iterator / IteratorAggregate (the iterator freed on end, break, return).
final class Store implements ArrayAccess
{
    /** @var array<int|string, mixed> */
    private array $d = [];
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? null; }
    public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
}

final class It implements Iterator
{
    private int $i = 0;
    /** @param string[] $d */
    public function __construct(private array $d) {}
    public function current(): mixed { return $this->d[$this->i]; }
    public function key(): mixed { return $this->i; }
    public function next(): void { $this->i++; }
    public function rewind(): void { $this->i = 0; }
    public function valid(): bool { return $this->i < \count($this->d); }
}

final class Agg implements IteratorAggregate
{
    public function __construct(private int $n) {}
    public function getIterator(): Iterator { return new It(["a" . $this->n, "b", "c"]); }
}

function store(): mixed { return new Store(); }
function agg(int $i): mixed { return new Agg($i); }

function len(mixed $s): int { $t = 0; foreach ($s as $v) { $t += \strlen($v); } return $t; }
function first(mixed $s): int { foreach ($s as $v) { return \strlen($v); } return 0; }
function brk(mixed $s): int { $t = 0; foreach ($s as $k => $v) { if ($k > 0) { break; } $t += \strlen($v); } return $t; }

function work(mixed $st, int $i): int
{
    $st["k" . ($i % 7)] = "v" . $i;
    $st[$i % 5] = [$i];
    $n = \strlen($st["k" . ($i % 7)]) + (isset($st["zz"]) ? 1 : 0) + \strlen($st["none"] ?? "dd");
    $a = agg($i);
    $n += len($a) + first($a) + brk($a) + len(new It(["x" . $i]));
    return $n;
}

$st = store();
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += work($st, $i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += work($st, $i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
