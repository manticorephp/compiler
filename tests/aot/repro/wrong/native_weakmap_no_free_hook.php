<?php
// Native: WeakMap / WeakReference never learn of their object's death and cannot iterate (no free-path hook, __mc_obj_from_addr is the stdlib twin).
// issue: #807
// @native
$m = new WeakMap();
$a = new stdClass();
$m[$a] = 1;
echo count($m), "\n";
foreach ($m as $k => $v) { echo get_class($k), "=", $v, "\n"; }
$r = WeakReference::create($a);
unset($a, $k);
echo count($m), "\n";
var_dump($r->get());
