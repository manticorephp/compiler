<?php
// Native hash tables (HmapRuntime): int / string / object keys kept apart ('1' vs 1), replace in place, delete and
// re-add (order), compaction and growth past many tombstones, clone independence, clear, invalid keys, a Set,
// destructor order on free, and Map / Set cycles the collector must follow (keys and values).
use Manticore\Ds\{Map, Set};

$m = new Map();
$m->set(1, 'int'); $m->set('1', 'str'); $m->set('a', 'A'); $m[2] = 'two';
echo count($m), ' ', $m->get(1), ' ', $m->get('1'), ' ', $m['a'], ' ', $m->has(3) ? 'y' : 'n', "\n";
$m->set('a', 'A2'); echo $m['a'], ' ', count($m), "\n";
$m->remove(1); $m->set(1, 'back');
foreach ($m as $k => $v) { echo var_export($k, true), '=>', $v, ' '; }
echo "\n";
$o1 = new stdClass(); $o2 = new stdClass();
$m->set($o1, 'o1'); $m->set($o2, 'o2'); echo $m->get($o1), $m->get($o2), ' ', count($m), "\n";
$big = new Map();
for ($i = 0; $i < 2000; $i++) { $big->set("k$i", $i); }
for ($i = 0; $i < 1990; $i++) { $big->remove("k$i"); }
for ($i = 0; $i < 50; $i++) { $big->set($i, $i * $i); }
echo count($big), ' ', $big->get('k1995'), ' ', $big->get(49), ' ', implode(',', array_slice($big->keys()->toArray(), 0, 12)), "\n";
$c = clone $m; $c->set('a', 'clone'); $c->remove('1');
echo $m['a'], ' ', $c['a'], ' ', count($m), ' ', count($c), "\n";
$m->clear(); echo count($m), ' ', $m->has('a') ? 'y' : 'n', "\n";
try { $m->set(1.5, 'x'); } catch (\Throwable $e) { echo get_class($e), "\n"; }
$s = new Set();
$s->add(3); $s->add('3'); $s->add(3); $s->add('x');
echo count($s), ' ', $s->has(3) ? 'y' : 'n', $s->has('3') ? 'y' : 'n', $s->has(4) ? 'y' : 'n', "\n";
$s->remove('3'); echo implode(',', $s->toArray()), "\n";
class D { public function __construct(public string $n) {} public function __destruct() { echo "dtor {$this->n}\n"; } }
$d = new Map(); $d->set('p', new D('p')); $d->set('q', new D('q')); $d->set('p', new D('p2'));
echo "replaced\n"; unset($d); echo "map gone\n";
final class Node { public ?Map $m = null; public ?Set $s = null; public function __destruct() { echo "node dtor\n"; } }
$n = new Node(); $n->m = new Map(); $n->m->set('self', $n); unset($n);
$k = new Node(); $k->m = new Map(); $k->m->set($k, 1); unset($k);
$t = new Node(); $t->s = new Set(); $t->s->add($t); unset($t);
echo 'collected ', gc_collect_cycles(), "\n";
