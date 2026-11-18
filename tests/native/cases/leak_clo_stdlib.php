<?php
// The callback stdlib with counted values: map / filter / reduce / usort / uasort / uksort / sort flags.
final class It
{
    public function __construct(public string $n, public int $w) {}
}

function work(int $i): int
{
    $s = ["s" . $i, "t" . ($i % 7), "u"];
    $m = array_map(fn(string $x): string => $x . "!", $s);
    $f = array_filter($m, fn(string $x): bool => strlen($x) > 2);
    $r = array_reduce($f, fn(string $c, string $x): string => $c . $x, "");
    $items = [new It("a" . $i, 3), new It("b", 1), new It("c", 2)];
    usort($items, fn(It $x, It $y): int => $x->w <=> $y->w);
    $as = ["k" . $i => 3, "j" => 1, "l" => 2];
    uasort($as, fn(int $x, int $y): int => $x <=> $y);
    uksort($as, fn(string $x, string $y): int => strcmp($x, $y));
    $w = $s;
    sort($w, SORT_STRING | SORT_FLAG_CASE);
    $up = array_map('strtoupper', $s);
    return strlen($r) + strlen($items[0]->n) + count($as) + strlen($w[0]) + strlen($up[2]);
}

$n = 0;
for ($i = 0; $i < 2000; $i++) {
    $n += work($i);
}
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $n += work($i);
}
$after = memory_get_peak_usage();
echo $n, "\n";
echo $after - $before < 2000000 ? "flat\n" : "leak " . ($after - $before) . "\n";
