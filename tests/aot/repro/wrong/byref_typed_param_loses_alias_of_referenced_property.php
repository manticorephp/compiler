<?php
// A by-reference int parameter given a property that is also referenced works on a copy: writes through the other reference are lost on the native backend.
// issue: #1167
// @native
class Q { public int $n = 2; }
function hook(int &$x, Q $q): void { $r = &$q->n; $r = 10; $x++; echo $q->n, "\n"; }
$q = new Q; hook($q->n, $q); echo $q->n, "\n";
