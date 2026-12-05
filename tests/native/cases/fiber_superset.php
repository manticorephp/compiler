<?php
// Superset (the LLVM path's prelude/fiber.php, used by the async scheduler): Fiber::stackSize / setStackSize (rounded
// to 16 KB, at least 64 KB) and reclaim() of a terminated fiber (a no-op on any other; getReturn still works).
// Expected by hand.
echo Fiber::stackSize(), "\n";
Fiber::setStackSize(100000);
echo Fiber::stackSize(), "\n";
Fiber::setStackSize(1000);
echo Fiber::stackSize(), "\n";
$f = new Fiber(function (): string { Fiber::suspend(); return "r"; });
$f->start();
$f->reclaim();
var_dump($f->isSuspended());
$f->resume();
$f->reclaim();
$f->reclaim();
echo $f->getReturn(), "\n";
$total = 0;
for ($i = 0; $i < 1000; $i++) { $g = new Fiber(fn(int $x) => $x * 2); $g->start($i); $total += $g->getReturn(); $g->reclaim(); }
echo $total, "\n";
