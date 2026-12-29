<?php
class S { public $u = [1, 2]; public array $t = [1, 2]; private int $i = 3; }
function g(S $o) { $r = &$o->u; unset($r); $c = clone $o; $c->u = 7; echo json_encode($o), "\n"; $r = &$o->t; unset($r); $c = clone $o; $c->t = []; echo json_encode($o), "\n"; }
function h(S $o) { $r = &$o->t; unset($r); var_dump($o); $s = (array)$o; $s['t'] = 3; $gv = get_object_vars($o); $gv['t'] = 4; echo json_encode($o), "\n"; }
function k(S $o) { $r = &$o->t; $q = &$o->u[1]; var_dump($o); $s = (array)$o; $s['t'] = [8]; echo json_encode([$o, $r]), "\n"; }
function d(S $o, string $n) { foreach ($o->$n as &$v) { $v++; } $s = (array)$o; $s[$n] = 'x'; $s = get_object_vars($o); $s[$n] = 'y'; var_dump($o); }
$os = [new S, new S, new S, new S, new S]; g($os[0]); h($os[1]); k($os[2]); d($os[3], "t"); d($os[4], "u");
