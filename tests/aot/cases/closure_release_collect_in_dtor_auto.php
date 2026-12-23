<?php
// The automatic collection may start in the destructor of a captured object:
// the closure env being dropped must not give its captures back twice.
function cycle(): void { $f = function () use (&$f) { return $f; }; }
class Node { public ?Node $me = null; }
class Churn {
    // More closure cycles than the collection threshold; the objects are the allocations that check it.
    public function __destruct() { for ($i = 0; $i < 30000; $i++) { cycle(); $n = new Node; $n->me = $n; } }
}
function mk(object $d, string $s): Closure { $l = []; return function () use ($d, $s, &$l) { return strlen($s) + count($l); }; }
$keep = implode('-', range(1, 20));
$g = mk(new Churn, $keep);
$g = null;
$junk = [];
for ($i = 0; $i < 50; $i++) { $junk[] = implode('+', range(1, 20 + $i % 2)); }
echo $keep, "\n";
gc_collect_cycles();
