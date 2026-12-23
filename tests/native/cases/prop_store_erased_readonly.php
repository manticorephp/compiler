<?php
// A store into a readonly property through an erased receiver raises the readonly Error, not the type error.
class RO { public function __construct(public readonly int $v = 3) {} }
class Lazy { public readonly int $v; }
function put(mixed $o, mixed $x): void { $o->v = $x; }
foreach ([new RO, new Lazy] as $o) {
    foreach (["abc", 5] as $x) {
        try { put($o, $x); } catch (Error $e) { echo get_class($e), ': ', $e->getMessage(), "\n"; }
    }
}
