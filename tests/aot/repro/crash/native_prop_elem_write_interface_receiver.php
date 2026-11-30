<?php
// native: an element write through a property of an interface-typed receiver is refused (was an internal compiler error).
// issue: #853
// @native
interface Fmt {}
class Plain implements Fmt { public array $styles = ['a']; }
function f(Fmt $f): void { $f->styles[] = 'b'; }
$p = new Plain(); f($p); echo count($p->styles), "\n";
