<?php
// The cycle collector frees closures that close a cycle through a by-reference capture.
final class D
{
    public function __construct(public string $n) {}
    public function __destruct() { echo "dtor {$this->n}\n"; }
}

function selfCapture(): void
{
    $o = new D('self');
    $f = function () use (&$f, $o) { return $o->n; };
    echo 'call: ', $f(), "\n";
}

function arrayCapture(): void
{
    $o = new D('array');
    $list = [];
    $f = function () use (&$list, $o) { return \count($list) . $o->n; };
    $list[] = $f;
    echo 'call: ', $f(), "\n";
}

function noCycle(): void
{
    $o = new D('plain');
    $x = 1;
    $f = function () use (&$x, $o) { $x++; };
    unset($o);
    $f();
    $f = null;
    echo "dropped, x={$x}\n";
}

function liveRef(): \Closure
{
    $n = 10;
    $inc = function () use (&$n) { return ++$n; };
    $inc();
    $get = function () use (&$n) { return $n; };
    $inc = null;
    return $get;
}

selfCapture();
echo "after selfCapture\n";
arrayCapture();
echo "after arrayCapture\n";
gc_collect_cycles();
echo "after gc\n";
noCycle();
echo "after noCycle\n";
$get = liveRef();
gc_collect_cycles();
echo 'live: ', $get(), "\n";
$walk = static function (array $a): int {
    array_walk_recursive($a, $c = static function (&$v) use (&$c) { $v = (string) $v; });
    return \count($a);
};
$m0 = memory_get_peak_usage();
$n = 0;
for ($i = 0; $i < 100000; $i++) {
    $n += $walk([$i, [$i]]);
    if ($i % 1000 === 0) { gc_collect_cycles(); }
}
$mb = (memory_get_peak_usage() - $m0) >> 20;
echo $n === 200000 && $mb < 4 ? "flat\n" : "LEAK {$mb} MB\n";
