<?php
// Allocating and dropping objects with string / array / object slots keeps memory flat.
final class Item
{
    /** @var int[] */
    public array $hist = [];
    public ?Item $link = null;
    public function __construct(public string $name, public float $w) {}
    public function touch(int $i): void
    {
        $this->hist[] = $i;
        $this->name = $this->name . "." . $i;
    }
}

function churn(int $n): int
{
    $total = 0;
    $prev = null;
    for ($i = 0; $i < $n; $i++) {
        $it = new Item("it" . $i, $i * 0.5);
        $it->touch($i);
        $it->touch($i + 1);
        $it->link = new Item("x", 1.0);
        if ($prev !== null && $i % 3 === 0) {
            $it->link = $prev;
        }
        $prev = $it;
        $total += strlen($it->name) + count($it->hist);
    }
    return $total;
}

function chain(int $n): int
{
    $head = null;
    for ($i = 0; $i < $n; $i++) {
        $x = new Item("c", 0.0);
        $x->link = $head;
        $head = $x;
    }
    $c = 0;
    while ($head !== null) {
        $c++;
        $head = $head->link;
    }
    return $c;
}

echo churn(1000), " ", chain(1000), "\n";
$m1 = memory_get_peak_usage();
echo churn(200000), "\n";
for ($r = 0; $r < 50; $r++) {
    chain(2000);
}
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK\n";
