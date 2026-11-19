<?php
// A fiber destroyed while suspended is unwound as php does: catch blocks do not see it, finally blocks run
// innermost first, locals are released (destructors in php's order), code after the finally does not run. Also a
// fiber never started, a finished one, nested suspended fibers, a generator suspended inside, and fibers still
// suspended when the script ends.
class D { public function __construct(public string $n) {} public function __destruct() { echo "dtor {$this->n}\n"; } }
function inner(): void { $d = new D("inner"); try { Fiber::suspend(1); echo "not\n"; } finally { echo "fin inner\n"; } }
$f = new Fiber(function () {
    $x = new D("outer");
    try { inner(); } catch (Throwable $e) { echo "caught ", get_class($e), "\n"; } finally { echo "fin outer\n"; }
    echo "after\n";
});
$f->start();
echo "unset\n";
unset($f);
echo "--\n";
$n = new Fiber(function () { echo "never\n"; });
unset($n);
$t = new Fiber(function () { return new D("ret"); });
$t->start();
unset($t);
echo "--\n";
function gen() { $d = new D("gen"); try { yield 1; Fiber::suspend("in gen"); yield 2; } finally { echo "fin gen\n"; } }
$g = new Fiber(function () { foreach (gen() as $v) { echo "v $v\n"; } });
echo $g->start(), "\n";
$g = null;
echo "--\n";
$o = new Fiber(function () {
    $i = new Fiber(function () { $d = new D("nested inner"); Fiber::suspend("i"); });
    $i->start();
    $d = new D("nested outer");
    try { Fiber::suspend("o"); } finally { echo "fin nested outer\n"; }
});
$o->start();
$o = null;
echo "--\n";
$keep = new Fiber(function () { $d = new D("at end"); try { Fiber::suspend(); } finally { echo "fin at end\n"; } });
$keep->start();
echo "end\n";
