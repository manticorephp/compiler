<?php
// var_dump / print_r / var_export / (array) of objects in a loop: the views, cells and strings are all freed.
enum Tone: int
{
    case Soft = 1;
    case Loud = 2;
}

class Box
{
    public string $name;
    protected array $items = [];
    private ?Box $inner = null;
    public $any = 3.5;
    public Tone $tone = Tone::Loud;

    public function __construct(string $n, ?Box $in)
    {
        $this->name = $n . "-" . \strlen($n);
        $this->items = [1, 2, $n];
        $this->inner = $in;
    }
}

function churn(int $i): int
{
    $b = new Box("b" . $i, new Box("in", null));
    $s = print_r($b, true);
    $t = var_export($b, true);
    $v = (array)$b;
    $w = print_r(Tone::Soft, true);
    return \strlen($s) + \strlen($t) + \count($v) + \strlen($w);
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += churn($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += churn($i);
}
$after = memory_get_peak_usage();
echo $n > 0 ? "ok\n" : "bad\n";
echo $after - $before < 4000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
