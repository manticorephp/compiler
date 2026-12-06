<?php
// objects released while still referenced elsewhere become cycle roots once (purple); repeated releases are no-ops
class N { public $o; public $id; function __construct($i) { $this->id = $i; } function __destruct() { echo "d", $this->id, " "; } }
class Leaf { public int $v = 1; }
$x = new N(1);
$y = $x;
for ($i = 0; $i < 5; $i++) { $t = $x; unset($t); }
$leaf = new Leaf; for ($i = 0; $i < 5; $i++) { $t = $leaf; unset($t); }
echo "alive\n";
$a = new N(2); $b = new Leaf; $a->o = $b; $b->v = 5; $a->id = 2; $b2 = new N(3); $a->o = [$b, $b2]; $b2->o = $a; unset($b2);
unset($a, $b);
echo gc_collect_cycles() > 0 ? "gc\n" : "none\n";
$c = new N(4); $c->o = $c; $d = $c; unset($c); unset($d);
echo gc_collect_cycles() > 0 ? "gc\n" : "none\n";
$list = [];
for ($i = 0; $i < 4; $i++) { $list[] = new N(10 + $i); }
foreach ($list as $o) { $p = $o; unset($p); }
$list = null;
echo "\nend\n";
unset($x, $y);
echo "\n";
