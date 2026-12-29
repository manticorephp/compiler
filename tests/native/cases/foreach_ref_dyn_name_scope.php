<?php
class A { public array $l = ['a', 'b', 'c']; }
function gen(object $o, string $n) { foreach ($o->$n as $k => &$v) { $v .= '1'; yield $k => $v; } unset($v); yield 'end' => count($o->$n); }
$a = new A; foreach (gen($a, 'l') as $k => $v) { echo "$k=$v\n"; } echo json_encode($a), "\n";
function thr(A $o, string $n): void { foreach ($o->$n as &$v) { $v = 'T'; throw new Exception('x'); } }
try { thr($a, 'l'); } catch (Exception $e) { $b = clone $a; $b->l = []; echo json_encode($a), "\n"; }
function ret(A $o, string $n) { foreach ($o->$n as &$v) { if ($v === 'b1') { return clone $o; } } return null; }
$c = ret($a, 'l'); unset($a->l[0]); echo json_encode([$a, count($c->l) >= 2]), "\n";
$fs = []; foreach ($a->{'l'} as $k => &$q) { $fs[] = function () use (&$q) { $q .= '?'; return $q; }; } unset($q);
foreach ($fs as $f) { echo $f(), "\n"; } echo json_encode($a), "\n";
function many(?A $o, string $n): void { foreach ($o->$n as &$v) { $v = 0; } }
try { many(null, 'l'); } catch (Error $e) { echo $e->getMessage(), "\n"; }
