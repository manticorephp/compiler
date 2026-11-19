<?php
// Fibers in hot loops keep memory flat: fibers abandoned while suspended (unwound: finally, locals), finished ones
// (return values), exceptions thrown out of fibers and into them, values passed both ways, nested fibers, a generator
// suspended inside a fiber, fibers never started.
final class Box { public function __construct(public string $s) {} }
function step(int $i): string {
    $b = new Box("s" . $i);
    try {
        $got = Fiber::suspend($b->s);
        return $got . $b->s;
    } finally {
        $b = null;
    }
}
function gen(int $n) { $k = new Box("g"); for ($i = 0; $i < $n; $i++) { Fiber::suspend($k->s . $i); yield $i; } }
function work(int $i): int
{
    $len = 0;
    $f = new Fiber(fn(int $x) => step($x));
    $len += strlen($f->start($i));
    unset($f);
    $g = new Fiber(fn(int $x) => step($x));
    $len += strlen($g->start($i));
    $g->resume("r" . $i);
    $len += strlen($g->getReturn());
    $e = new Fiber(function (string $m) { Fiber::suspend(); throw new RuntimeException($m); });
    $e->start("boom" . $i);
    try { $e->resume(); } catch (RuntimeException $x) { $len += strlen($x->getMessage()); }
    $t = new Fiber(function () { try { Fiber::suspend(1); } catch (LogicException $x) { return new Box($x->getMessage()); } });
    $t->start();
    $t->throw(new LogicException("in" . $i));
    $len += strlen($t->getReturn()->s);
    $o = new Fiber(function () use ($i) {
        $in = new Fiber(fn() => Fiber::suspend(new Box("inner" . $i)));
        $v = $in->start();
        Fiber::suspend($v->s);
        return "outer";
    });
    $len += strlen($o->start());
    $o = null;
    $q = new Fiber(function () { foreach (gen(3) as $v) { } });
    $len += strlen($q->start());
    $q->resume();
    $q = null;
    $n = new Fiber(fn() => new Box("never"));
    return $len;
}
function run(int $n): int { $t = 0; for ($i = 0; $i < $n; $i++) { $t += work($i); } return $t; }
echo run(1000), "\n";
$m1 = memory_get_peak_usage();
echo run(200000), "\n";
$mb = (memory_get_peak_usage() - $m1) >> 20;
echo $mb < 4 ? "flat\n" : "LEAK $mb\n";
