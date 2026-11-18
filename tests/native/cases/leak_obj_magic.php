<?php
// __get results (strings, objects, arrays as mixed) held per site and freed, __set / __call / __invoke in a loop.
class Leaf
{
    public function __construct(public string $s) {}
}

class Bag
{
    private array $d = [];

    public function __get(string $n): mixed
    {
        return $n === 'leaf' ? new Leaf("l" . \count($this->d)) : ($this->d[$n] ?? "none-" . $n);
    }

    public function __set(string $n, mixed $v): void
    {
        $this->d[$n] = $v;
    }

    public function __call(string $m, array $a): mixed
    {
        return $m . \count($a);
    }

    public function __invoke(string $x): string
    {
        return $x . "!";
    }
}

function work(Bag $b, int $i): int
{
    $b->k = "v" . $i;
    $n = \strlen($b->k) + \strlen($b->missing);
    $leaf = $b->leaf;
    if ($leaf instanceof Leaf) {
        $n += \strlen($leaf->s);
    }
    $n += \strlen($b->go($i, $i)) + \strlen($b("x" . $i));
    return $n;
}

$b = new Bag();
$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += work($b, $i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 300000; $i++) {
    $n += work($b, $i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
