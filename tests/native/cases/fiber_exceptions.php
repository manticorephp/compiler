<?php
// Exceptions and fibers: uncaught in the fiber reaches start() / resume() (class, message, line, previous); throw()
// raises at the suspension point, caught there or escaping to the thrower; finally inside the fiber runs; a fiber
// catches and goes on; an exception thrown by a nested fiber crosses both.
final class Res { public function __construct(public string $n) {} public function __destruct() { echo "free {$this->n}\n"; } }
$f = new Fiber(function () {
    $r = new Res("a");
    try {
        Fiber::suspend(1);
        throw new RuntimeException("from fiber", 7, new LogicException("prev"));
    } finally {
        echo "finally a\n";
    }
});
$f->start();
try { $f->resume(); } catch (RuntimeException $e) {
    echo get_class($e), " ", $e->getMessage(), " ", $e->getCode(), " ", $e->getLine(), " ", get_class($e->getPrevious()), "\n";
}
var_dump($f->isTerminated());
$g = new Fiber(function () {
    $n = 0;
    while (true) {
        try { $v = Fiber::suspend($n); echo "value $v\n"; }
        catch (DomainException $e) { echo "caught inside ", $e->getMessage(), "\n"; $n++; }
        if ($n >= 2) { break; }
    }
    $r = new Res("g");
    Fiber::suspend("last");
    echo "unreachable\n";
});
var_dump($g->start());
$g->resume("v1");
var_dump($g->throw(new DomainException("d1")));
var_dump($g->throw(new DomainException("d2")));
try { $g->throw(new InvalidArgumentException("out")); } catch (InvalidArgumentException $e) { echo "escaped ", $e->getMessage(), "\n"; }
var_dump($g->isTerminated());
$outer = new Fiber(function () {
    $inner = new Fiber(function () { Fiber::suspend(); throw new Exception("inner boom"); });
    $inner->start();
    try { $inner->resume(); } finally { echo "outer finally\n"; }
});
try { $outer->start(); } catch (Exception $e) { echo "main got ", $e->getMessage(), "\n"; }
$h = new Fiber(function (): int { try { throw new Exception("x"); } catch (Exception $e) { return strlen($e->getMessage()) + Fiber::suspend(5); } });
echo $h->start(), "\n";
$h->resume(10);
echo $h->getReturn(), "\n";
echo "end\n";
