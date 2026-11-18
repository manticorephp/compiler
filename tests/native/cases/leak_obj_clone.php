<?php
// clone in a loop: copied strings, arrays (copy-on-write after the clone writes), objects and cells are freed.
class Part
{
    public array $xs = [1, 2, 3];
}

class Whole
{
    public string $s;
    public Part $p;
    public $c;
    public array $tags = ["a", "b"];

    public function __construct(int $i)
    {
        $this->s = "w" . $i;
        $this->p = new Part();
        $this->c = [$i, "x" . $i];
    }

    public function __clone()
    {
        $this->p = clone $this->p;
        $this->p->xs[] = 4;
    }
}

function round1(int $i): int
{
    $w = new Whole($i);
    $v = clone $w;
    $v->tags[] = "c" . $i;
    $v->s = $v->s . "!";
    return \count($v->tags) + \count($w->tags) + \count($v->p->xs) + \strlen($v->s);
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += round1($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 300000; $i++) {
    $n += round1($i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
