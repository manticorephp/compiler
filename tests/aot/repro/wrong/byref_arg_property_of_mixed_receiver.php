<?php
// Passing a typed property of a mixed receiver by reference throws "Cannot pass property" on the native backend when some reference to that property exists.
// issue: #1166
// @native
class Q { public int $n = 2; }
function twice(int &$x): void { $x *= 2; }
function g(mixed $o): void { twice($o->n); }
$q = new Q; $r = &$q->n; g($q); echo $q->n, "\n";
