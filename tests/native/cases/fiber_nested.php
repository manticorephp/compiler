<?php
// Nested fibers: a fiber starts and resumes others, suspend returns to the innermost resumer, getCurrent names the
// running one, the outer fiber stays running while an inner one runs, a fiber resumed from inside another one than
// the one that started it, and a ring of fibers passing a token.
final class Log { public array $l = []; }
$log = new Log();
$a = new Fiber(function () use ($log) {
    $b = new Fiber(function () use ($log) {
        $log->l[] = "b1";
        $x = Fiber::suspend("from b");
        $log->l[] = "b2 $x";
        return "b done";
    });
    $log->l[] = "a1 " . $b->start();
    $log->l[] = "a running " . var_export(Fiber::getCurrent() !== $b, true);
    $y = Fiber::suspend($b);
    $log->l[] = "a2 $y";
    $b->resume("via a");
    $log->l[] = "a3 " . $b->getReturn();
    return "a done";
});
$b = $a->start();
echo get_class($b), " ", var_export($a->isRunning(), true), var_export($b->isSuspended(), true), "\n";
$a->resume("main");
echo $a->getReturn(), "\n";
echo implode("\n", $log->l), "\n";
$c = new Fiber(function () { return Fiber::suspend(1) . "c"; });
$c->start();
$d = new Fiber(function () use ($c) { $c->resume("from d "); return Fiber::getCurrent() === null ? "x" : "d"; });
$d->start();
echo $c->getReturn(), " ", $d->getReturn(), "\n";
$ring = [];
for ($i = 0; $i < 5; $i++) {
    $ring[] = new Fiber(function (int $id) {
        $t = 0;
        for ($r = 0; $r < 3; $r++) { $t = Fiber::suspend($t + $id); }
        return $t;
    });
}
$tok = 0;
foreach ($ring as $i => $f) { $tok = $f->start($i) + $tok; }
for ($r = 0; $r < 3; $r++) { foreach ($ring as $f) { $v = $f->resume($tok); if ($v !== null) { $tok = $v; } } }
foreach ($ring as $f) { echo $f->getReturn(), " "; }
echo "\n";
function depth(int $n): int { if ($n === 0) { return Fiber::suspend(0); } $f = new Fiber(fn() => depth($n - 1)); $v = $f->start(); while (!$f->isTerminated()) { $v = $f->resume($v); } return $f->getReturn() + 1; }
$top = new Fiber(fn() => depth(20));
var_dump($top->start());
echo $top->getReturn(), "\n";
