<?php
// References to a property of a property (`$r = &$l->a->x`, `[&$l->a->u]`): the slot promoted through the inner object.
class P { public int $x = 1; public $u = "a"; public array $l = [1]; }
class L { public P $a; function __construct() { $this->a = new P(); } }
$l = new L();
$r = &$l->a->x;
$r = 7;
$q = &$l->a->u;
$q .= "b";
$w = [&$l->a->u];
$w[0] .= "c";
echo $l->a->x, $l->a->u, "\n";
try { $r = "zz"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$l->a = new P();
echo $r, $q, $l->a->x, "\n";
$m0 = memory_get_peak_usage();
for ($i = 0; $i < 200000; $i++) {
    $o = new L();
    $z = &$o->a->x;
    $z = $i;
    $y = [&$o->a->u];
    $y[0] = "s" . $i;
}
echo $o->a->x, $o->a->u, "\n";
echo memory_get_peak_usage() - $m0 < 2000000 ? "flat" : "leak", "\n";
