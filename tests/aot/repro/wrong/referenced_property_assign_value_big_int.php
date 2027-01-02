<?php
// Assigning an int past 48 bits to a referenced int property yields a garbage value of the assignment on the native backend.
// issue: #1171
// @native
class Q { public int $n = 2; }
function put(Q $q, mixed $v): mixed { return $q->n = $v; }
$q = new Q; $r = &$q->n; $z = put($q, PHP_INT_MAX - 1); echo $z, " ", $q->n, "\n";
