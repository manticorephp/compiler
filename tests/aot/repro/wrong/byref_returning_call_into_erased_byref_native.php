<?php
// A by-reference returning function's result passed to a by-reference parameter of an erased callable is not written through
// issue: #990
function &gr(): int { static $x = 1; return $x; }
function g(mixed $f): void
{
    try { $f(gr()); } catch (Error $e) { echo get_class($e), "\n"; }
    echo gr(), "\n";
}
g(function (&$v) { $v = 2; });
// the same through a callee known only at run time
class C { private int $y = 1; public function &m(): int { return $this->y; } public function show(): void { echo $this->y, "\n"; } }
function h(mixed $f, mixed $h, mixed $cb, Closure $fc, Closure $mc, C $c): void
{
    foreach ([$h, $fc, $mc, $cb] as $callee) {
        try { $f($callee()); } catch (Error $e) { echo get_class($e), "\n"; }
    }
    echo gr(), "\n";
    $c->show();
}
$c = new C();
h(function (&$v) { $v = 3; }, 'gr', [$c, 'm'], gr(...), $c->m(...), $c);
