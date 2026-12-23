<?php
// A literal passed to a by-reference parameter of a method on an erased receiver is accepted silently instead of throwing "could not be passed by reference"
// issue: #985
class C
{
    public function m(&$x) { $x = 5; return 'method'; }
    public static function s(&$x) { $x = 5; return 'static'; }
}
function h(mixed $o, mixed $cls): void
{
    try { echo $o->m(1), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
    try { echo $cls::s(1), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
    $cb = [$o, 'm'];
    try { echo $cb(1), "\n"; } catch (Error $e) { echo $e->getMessage(), "\n"; }
}
h(new C(), C::class);
