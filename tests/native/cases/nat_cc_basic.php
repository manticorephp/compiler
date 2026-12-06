<?php
// @nbe-check
// Cycle collector: object cycles of 1..3 nodes, string members, a live cycle kept, a reassigned one freed.
class N { public ?N $ref = null; public string $tag = ''; public array $items = []; }
function self1(): void { $a = new N(); $a->ref = $a; }
function two(): void { $a = new N(); $b = new N(); $a->ref = $b; $b->ref = $a; }
function three(): void { $a = new N(); $b = new N(); $c = new N(); $a->ref = $b; $b->ref = $c; $c->ref = $a; }
function strs(): void { $a = new N(); $b = new N(); $a->tag = str_repeat('a', 40); $b->tag = str_repeat('b', 40); $a->ref = $b; $b->ref = $a; }
function mk(): N { $a = new N(); $b = new N(); $a->ref = $b; $b->ref = $a; $b->tag = 'kept'; return $a; }
function chain(int $n): void { $h = new N(); $p = $h; for ($i = 0; $i < $n; $i++) { $q = new N(); $p->ref = $q; $p = $q; } $p->ref = $h; }
self1(); echo 'self=', gc_collect_cycles(), "\n";
two(); echo 'two=', gc_collect_cycles(), "\n";
three(); echo 'three=', gc_collect_cycles(), "\n";
strs(); echo 'str=', gc_collect_cycles(), "\n";
echo 'empty=', gc_collect_cycles(), "\n";
$x = mk();
echo 'live=', gc_collect_cycles(), ' ', $x->ref->tag, "\n";
$x = mk();
echo 'reassigned=', gc_collect_cycles(), ' ', $x->ref->tag, "\n";
chain(20000);
echo 'chain=', gc_collect_cycles(), "\n";
$x = null;
echo 'last=', gc_collect_cycles(), "\n";
