<?php
// Property / method Errors of class and name switches share one raise block per line: message, class, line, file and trace.
class A { private $sec = 1; protected $pro = 2; public $pa = 3; }
class B { private $sec = 4; private $own = 5; public $pb = 6; }
class C { public $pc = 7; public function __destruct() { echo "~C\n"; } }

function show(Throwable $e): void
{
    echo get_class($e), ': ', $e->getMessage(), ' @', basename($e->getFile()), ':', $e->getLine(), "\n", $e->getTraceAsString(), "\n";
}
function rd(mixed $o, string $n): mixed
{
    return $o->$n;
}
function rdt(mixed $o): mixed
{
    return 'x' . str_repeat('y', 2) . $o->sec;
}
function fin(mixed $o, string $n): string
{
    $s = str_repeat('z', 3);
    try {
        try {
            return $s . $o->$n;
        } finally {
            echo "finally $n\n";
        }
    } catch (Error $e) {
        show($e);
    }
    return $s;
}
function call(mixed $o): mixed
{
    return $o->nope();
}
function all(): void
{
    foreach ([new A, new B, new C] as $o) {
        foreach (['sec', 'pro', 'own', 'pa', 'zz'] as $n) {
            try { echo var_export(rd($o, $n), true), "\n"; } catch (Error $e) { show($e); }
            echo fin($o, $n), "\n";
        }
        try { echo rdt($o), "\n"; } catch (Error $e) { show($e); }
        try { call($o); } catch (Error $e) { show($e); }
    }
}
all();
echo "end\n";
