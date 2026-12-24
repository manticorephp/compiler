<?php
// A collection that runs from the destructor of a captured object must not
// release the closure env a second time while it is still being dropped.
class D { public function __destruct() { gc_collect_cycles(); } }
function mk(object $d): Closure { $l = []; return function () use ($d, &$l) { return count($l); }; }
$g = mk(new D);
echo $g(), "\n";
$g = null;
echo "released\n";
// the same window for a box: its value dies while the box is being given back
function boxed(object $d): void { $box = [$d]; $f = function () use (&$box, &$f) { return count($box); }; echo $f(), "\n"; $f = null; }
boxed(new D);
gc_collect_cycles();
echo "end\n";
