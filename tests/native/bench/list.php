<?php
// linked list: 50 × build + walk 1e5 nodes.
final class Node { public ?Node $next = null; public function __construct(public int $v) {} }
function build(int $n): ?Node { $h = null; for ($i = 0; $i < $n; $i++) { $x = new Node($i); $x->next = $h; $h = $x; } return $h; }
function sum(?Node $h): int { $s = 0; while ($h !== null) { $s += $h->v; $h = $h->next; } return $s; }
$t = 0;
for ($r = 0; $r < 50; $r++) { $t += sum(build(100000)); }
echo $t, "\n";
