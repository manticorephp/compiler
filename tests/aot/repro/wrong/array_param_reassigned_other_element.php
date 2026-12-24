<?php
// an array parameter reassigned with elements of another type keeps the old element type
// issue: #1062
class Pt { function __construct(private string $p) {} function get(): string { return $this->p; } }
function f(Pt ...$p) { $p = array_map(static function (Pt $x): string { $y = $x->get(); return $y; }, $p); echo implode("|", $p); } f(new Pt("a"));
