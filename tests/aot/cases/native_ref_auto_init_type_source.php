<?php
// @native
class O { public ?int $n = null; public ?array $a = null; }
$o = new O;
try { $a['k'] = &$o->n; $a['k'][] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $a['k']['x']['y'] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $r = &$o->n; $r[] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $s = new stdClass; $s->p = &$o->n; $s->p[] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
$a['k'] = &$o->a; $a['k'][] = 1; $a['k'][] = 2;
echo json_encode($o), "\n";
// a nested write that throws past a separated level
function half(): void {
    $o = new O; $a = []; $a['m']['r'] = &$o->n; $a['m']['j'] = str_repeat('s', 3);
    $b = $a;
    try { $a['m']['r'][] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { $a['m']['r']['x']['y'] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    try { $a['m']['r'] = "s"; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
    $fill = [];
    for ($i = 0; $i < 8; $i++) { $fill[] = ['f' . $i => str_repeat('f', 3)]; }
    echo json_encode($a), json_encode($b), count($fill), "\n";
}
for ($n = 0; $n < 100; $n++) { half(); }
// an unset creates nothing
$u = new O; $c = []; $c['k'] = &$u->n; unset($c['k']['x']['y']); unset($c['k']['x']);
$d = ['p' => []]; $d['p']['k'] = &$u->n; unset($d['p']['k']['x']['y']); $ur = &$u->n; unset($ur['x']['y']); unset($ur['x']);
$s2 = new stdClass; $s2->p = &$u->n; unset($s2->p['x']['y']);
var_dump($u->n);
// a `?array` slot sharing its box with a `?int` one
$w = new O; $w->n = &$w->a;
try { $w->a[] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
try { $w->a['x']['y'] = 1; } catch (TypeError $e) { echo $e->getMessage(), "\n"; }
var_dump($w->n, $w->a);
