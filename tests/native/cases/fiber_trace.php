<?php
// Traces inside fibers: an exception made in a fiber records its line and file; getTrace names the fiber's frames
// above the resumer's call (the callable and the function it called), across suspend /
// resume (the shadow stack is parked per fiber), and the resumer's own frames after the fiber suspended stay intact.
// Ceiling: the full trace also lists the native Fiber's internal frames (fibers.md).
function leaf(int $n): Exception { return new Exception("e$n"); }
function body(int $n): void {
    $e = leaf($n);
    echo $e->getLine(), " ", basename($e->getFile()), "\n";
    echo $e->getTrace()[0]["function"], " ", $e->getTrace()[1]["function"], "\n";
    Fiber::suspend();
    $e2 = leaf($n + 1);
    echo $e2->getTrace()[0]['function'], " ", $e2->getTrace()[1]['function'], "\n";
}
function outerCall(Fiber $f): void { $f->start(1); }
function resumer(Fiber $f): void { $f->resume(); }
$f = new Fiber(function (int $n) { body($n); });
outerCall($f);
$m = leaf(9);
echo count($m->getTrace()), " ", $m->getLine(), "\n";
resumer($f);
function thrower(): void { throw new LogicException("from fiber"); }
$g = new Fiber(function () { thrower(); });
try { $g->start(); } catch (LogicException $e) { echo $e->getMessage(), " ", $e->getLine(), " ", $e->getTrace()[0]['function'], "\n"; }
