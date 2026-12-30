<?php
// A WeakReference to an object the cycle collector freed still answers the freed object.
class Q { public ?Q $next = null; }
function cycle(): WeakReference { $x = new Q; $y = new Q; $x->next = $y; $y->next = $x; return WeakReference::create($x); }
$w = cycle(); echo gc_collect_cycles(), " "; echo $w->get() === null ? "gone" : "alive", "\n";
