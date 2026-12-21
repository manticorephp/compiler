<?php
// A destructor or a Throwable's constructor reached through a runtime helper names its own frame into the entry of the
// frame that ran it, never into that frame's caller's: the traces below keep noNamed(), rdt() and outer().
class D { public function __destruct() { show(new Exception("d")); } }
class A { private $sec = 1; }
function show(Throwable $e): void
{
    $fs = [];
    foreach ($e->getTrace() as $f) { $fs[] = ($f['class'] ?? '') . ($f['type'] ?? '') . $f['function']; }
    echo get_class($e), ': ', $e->getMessage(), ' | ', implode(' < ', $fs), "\n";
}
function noNamed(int $x): int { $d = new D(); $d = null; return $x + 1; }
function rdt(mixed $o): mixed { return 'x' . $o->sec; }
function outer(int $x): int
{
    $r = noNamed($x) * 2;
    try { echo rdt(new A), "\n"; } catch (Error $e) { show($e); }
    return $r;
}
echo outer(1), "\n";
