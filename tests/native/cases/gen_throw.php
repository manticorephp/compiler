<?php
// Exceptions and generators: throw() caught inside (the catch yields again), throw() not caught (it leaves through
// the consumer, the generator is finished), throw() into an unstarted generator (it runs to the first yield), an
// exception escaping a resume, catch / finally around yields.
function g2() {
    try {
        yield 1;
    } catch (Exception $e) {
        echo "caught ", $e->getMessage(), "\n";
        yield 99;
    }
    yield 100;
}
$g = g2();
var_dump($g->throw(new Exception("in")));
$g->next();
var_dump($g->current());
$g = g2();
$g->current();
$g->next();
try { $g->throw(new Exception("after")); } catch (Exception $e) { echo "outer ", $e->getMessage(), "\n"; }
var_dump($g->valid());
function g3() { echo "before\n"; try { yield 1; } finally { echo "fin\n"; } }
$g = g3();
try { $g->throw(new RuntimeException("E")); } catch (RuntimeException $e) { echo "c ", $e->getMessage(), "\n"; }
var_dump($g->valid());
function boom(int $n) {
    for ($i = 0; $i < $n; $i++) {
        if ($i === 2) { throw new DomainException("at $i"); }
        yield $i;
    }
}
try {
    foreach (boom(5) as $v) { echo "v=$v\n"; }
} catch (DomainException $e) {
    echo "escaped: ", $e->getMessage(), "\n";
}
$b = boom(5);
$b->current();
$b->next();
try { $b->next(); } catch (DomainException $e) { echo "next threw\n"; }
var_dump($b->valid(), $b->current());
try { $b->getReturn(); } catch (Exception $e) { echo $e->getMessage(), "\n"; }
function nested() {
    try {
        try {
            yield 1;
            throw new Exception("inner");
        } finally {
            echo "inner finally\n";
        }
    } catch (Exception $e) {
        echo "outer catch ", $e->getMessage(), "\n";
        yield 2;
    } finally {
        echo "outer finally\n";
    }
    yield 3;
}
foreach (nested() as $k => $v) { echo "$k: $v\n"; }
