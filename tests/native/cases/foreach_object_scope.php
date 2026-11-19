<?php
// foreach over a plain object walks the properties visible from the loop's scope, keys unmangled, then the dynamic ones
class P
{
    public int $a = 1;
    protected int $b = 2;
    private int $c = 3;
    public function inside(): void
    {
        foreach ($this as $k => $v) {
            echo "P::inside $k=$v\n";
        }
    }
}
class Q extends P
{
    public string $d = 'd';
    private int $e = 5;
    public function sub(): void
    {
        foreach ($this as $k => $v) {
            echo "Q::sub $k=$v\n";
        }
    }
}
$p = new P();
foreach ($p as $k => $v) {
    echo "global $k=$v\n";
}
$p->inside();
$q = new Q();
foreach ($q as $k => $v) {
    echo "global Q $k=$v\n";
}
$q->sub();
$q->inside();
$n = 0;
$before = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    foreach ($q as $k => $v) {
        $n += strlen($k);
    }
}
echo $n, "\n";
echo memory_get_peak_usage() - $before < 2000000 ? "flat\n" : "leak\n";
