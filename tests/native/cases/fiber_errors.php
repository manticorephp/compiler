<?php
// FiberError messages exactly as php 8.5: suspend outside a fiber, start twice, resume / throw a fiber that is not
// suspended (unstarted, running, terminated), getReturn before the start, while suspended, after a throw, while running.
function t(callable $f): void { try { $f(); echo "no error\n"; } catch (Throwable $e) { echo get_class($e), ": ", $e->getMessage(), "\n"; } }
t(fn() => Fiber::suspend(1));
$f = new Fiber(function () { Fiber::suspend(1); });
t(fn() => $f->getReturn());
t(fn() => $f->resume());
t(fn() => $f->throw(new Exception("x")));
$f->start();
t(fn() => $f->start());
t(fn() => $f->getReturn());
$f->resume();
t(fn() => $f->resume());
t(fn() => $f->throw(new Exception("y")));
var_dump($f->getReturn());
$g = new Fiber(function () { throw new Exception("boom"); });
t(fn() => $g->start());
t(fn() => $g->getReturn());
var_dump($g->isTerminated());
$h = new Fiber(function () { Fiber::getCurrent()->resume(); });
t(fn() => $h->start());
$k = new Fiber(function () { Fiber::getCurrent()->getReturn(); });
t(fn() => $k->start());
$m = new Fiber(function () { Fiber::getCurrent()->start(); });
t(fn() => $m->start());
