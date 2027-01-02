<?php
// @native
// A key, a neighbour element or a float equal to the reference box header is not a box: nothing reads it as one.
class T { public int $n = 1; }
class P { public float $f = 0.0; public mixed $m = 1; }
function put(mixed &$x): void { $x = 5; }
function many(mixed &$a, mixed &$b, mixed &$c, mixed &$d, mixed &$e): void { $c = 5; $d = 5; }
$t = new T; $r = &$t->n; $r = 2;
$f = unpack('E', hex2bin('7E66000000000009'))[1];
$a = ['s' => 'x', 0x7E66000000000009 => 1, 'z' => null]; put($a[0x7E66000000000009]); echo json_encode(array_values($a)), "\n";
$l = [$f, 'x', null]; put($l[1]); echo $l[1], "\n";
$p = 'p'; $q = $f; $s = 's'; $u = 'u'; $w = 'w'; many($p, $q, $s, $u, $w); echo $s, $u, "\n";
$o = new P; $o->f = $f; put($o->m); echo $o->m, "\n";
function st(): void { $b = ['s' => 'x', 0x7E66000000000009 => 1, 'z' => null]; foreach ($b as &$v) { $v = 6; } unset($v); echo $b['s'], $b[0x7E66000000000009], $b['z'], "\n"; }
function fwd(): void { $b = ['s' => 'x', 0x7E66000000000009 => 1]; foreach ($b as &$v) { put($v); } unset($v); echo $b['s'], $b[0x7E66000000000009], "\n"; }
st();
fwd();
$c = $a; put($a['s']); echo $c['s'], $a['s'], "\n";
$m = [$f, ['k' => 'x']]; put($m[1]['k']); echo $m[1]['k'], "\n";
function loc(float $f): void { $d = ['x', $f]; $d[] = 'y'; put($d[2]); $g = $d; $g[2] = 'z'; echo $d[2], $g[2], "\n"; }
loc($f);
