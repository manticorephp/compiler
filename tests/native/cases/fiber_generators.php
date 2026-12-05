<?php
// Generators and fibers: a generator driven inside a fiber, a fiber suspending from a generator body (the generator
// keeps its place), fibers started and resumed from inside a generator, yield from across a suspend, and send().
function counter(int $n) { for ($i = 0; $i < $n; $i++) { $got = yield $i; if ($got !== null) { echo "sent $got\n"; } } return "c$n"; }
$f = new Fiber(function () {
    $g = counter(3);
    foreach ($g as $v) { echo "in fiber $v\n"; Fiber::suspend($v); }
    return $g->getReturn();
});
$v = $f->start();
while (!$f->isTerminated()) { echo "main $v\n"; $v = $f->resume(); }
echo $f->getReturn(), "\n";
function pausing() { $x = yield 1; echo "pausing got $x\n"; $y = Fiber::suspend("from gen"); yield $y; yield from counter(2); }
$h = new Fiber(function () {
    $g = pausing();
    echo $g->current(), "\n";
    $g->send("s1");
    echo "after send ", $g->current(), "\n";
    $g->next();
    while ($g->valid()) { echo "rest ", $g->key(), " ", $g->current(), "\n"; $g->next(); }
});
echo $h->start(), "\n";
$h->resume("resumed");
function driver() {
    $fib = new Fiber(function (string $p) { $q = Fiber::suspend($p . "1"); return $q . "2"; });
    yield $fib->start("x");
    yield "between";
    $fib->resume("y");
    yield $fib->getReturn();
}
foreach (driver() as $v) { echo "driver $v\n"; }
$gens = (function () { foreach ([1, 2] as $i) { $f = new Fiber(fn() => Fiber::suspend($i * 10) + 1); $a = $f->start(); $f->resume($a); yield $f->getReturn(); } })();
echo implode(",", iterator_to_array($gens)), "\n";
