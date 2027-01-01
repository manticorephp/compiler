<?php
// A nested write into a null element or property reads no box header from the word before it (a key, a float equal to the typed-box header).
class T { public int $n = 1; }
class Q { public float $f = 0.0; public $m = null; }
function f(): void { $a = [0x7E66000000000009 => null, 'y' => 'str', 'z' => 'w', 'q' => 2.5]; $a[0x7E66000000000009][] = 1; echo json_encode($a), "\n"; }
function k(): void { $a = [0x7E66000000000009 => null, 'y' => 'str', 'z' => 'w', 'q' => 2.5]; $a[0x7E66000000000009]['k'][] = 1; echo json_encode($a), "\n"; }
function g(Q $o): void { $o->m['a'][] = 1; echo json_encode($o->m), "\n"; }
function h(Q $o): void { $o->m = null; $o->m[] = 2; echo json_encode($o->m), "\n"; }
$t = new T; $r = &$t->n; $r = 2;
f(); k();
$o = new Q; $o->f = unpack('E', hex2bin('7E66000000000009'))[1];
g($o); h($o);
function loc(mixed $y): void { $y['a'][] = 3; echo json_encode($y), "\n"; }
loc(null);
