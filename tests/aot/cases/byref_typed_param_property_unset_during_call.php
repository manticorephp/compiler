<?php
// The box or object a by-reference property argument is written back into outlives the call, whatever the callee unsets
#[AllowDynamicProperties]
class Q { public string $s = "x"; public $u = "u"; }
function f(string &$x, Q $q): void { unset($q->s); $x = str_repeat("a", 40); }
function g(mixed &$x, Q $q): void { unset($q->u); $x = str_repeat("a", 40); }
function d(mixed &$x, Q $q): void { unset($q->dyn); $x = str_repeat("a", 40); }
function t(mixed &$x, Q $q): void { unset($q->u); $x = str_repeat("a", 40); throw new Exception("e"); }
function erased(mixed $q): void { g($q->u, $q); }
function drop(string &$x, ?Q &$q): void { $q = null; $k = [new Q, new Q]; $x = str_repeat("a", 40); echo $k[0]->s, $k[1]->u, "\n"; }
function dropErased(mixed &$x, mixed &$q): void { $q = null; $k = [new Q, new Q]; $x = str_repeat("a", 40); echo $k[0]->s, $k[1]->u, "\n"; }
for ($i = 0; $i < 2000; $i++) {
    $q = new Q; $r = &$q->s; unset($r); f($q->s, $q);
    $q = new Q; $r = &$q->u; unset($r); g($q->u, $q);
    $q = new Q; $r = &$q->u; unset($r); erased($q);
    $q = new Q; $q->dyn = str_repeat("z", 30); d($q->dyn, $q);
    $q = new Q; $r = &$q->s; unset($r); $n = 's'; f($q->$n, $q);
    $q = new Q; $r = &$q->u; unset($r); try { t($q->u, $q); } catch (Exception $e) {}
    $k = [str_repeat("b", 40), str_repeat("c", 40)];
}
$p = new Q; drop($p->s, $p);
$m = new Q; dropErased($m->u, $m);
echo "ok\n";
