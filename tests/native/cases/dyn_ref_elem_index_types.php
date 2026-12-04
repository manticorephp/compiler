<?php
// `$o->$name = &$refs[$i];` over a dynamic name: an int, a string and a mixed key reach one shared helper;
// the key semantics (numeric strings are int keys, a missing key vivifies null) and the aliasing must hold for each.
#[AllowDynamicProperties]
class P { public $a; public $b; public $c; }

function viaInt(object $o, string $n, array &$refs, int $i): void { $o->$n = &$refs[$i]; }
function viaStr(object $o, string $n, array &$refs, string $k): void { $o->$n = &$refs[$k]; }
function viaMixed($o, $n, &$refs, $k): void { $o->$n = &$refs[$k]; }

$refs = [1 => 'one', 2 => 'two', 'k' => 'kay'];
$p = new P;
viaInt($p, 'a', $refs, 1);
viaStr($p, 'b', $refs, '2');
viaMixed($p, 'c', $refs, 'k');
$refs[1] = 'ONE'; $refs[2] = 'TWO'; $refs['k'] = 'KAY';
echo $p->a, ' ', $p->b, ' ', $p->c, "\n";
$p->a = 'x'; $p->b = 'y'; $p->c = 'z';
echo $refs[1], ' ', $refs[2], ' ', $refs['k'], "\n";

viaInt($p, 'a', $refs, 9);
var_dump(array_key_exists(9, $refs), $refs[9]);
$p->a = 'nine';
echo $refs[9], "\n";
viaStr($p, 'dyn', $refs, '7');
$refs[7] = 'seven';
echo $p->dyn, ' ', array_key_exists(7, $refs) ? 'int-key' : 'no', "\n";
viaMixed($p, 'b', $refs, 3.0);
$refs[3] = 'three';
echo $p->b, "\n";
viaMixed($p, 'c', $refs, true);
$refs[1] = 'bool-one';
echo $p->c, "\n";
