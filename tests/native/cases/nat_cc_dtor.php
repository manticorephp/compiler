<?php
// @nbe-check
// Cycle collector: destructors of a collected cycle run first in discovery order, a resurrected object survives intact.
class N { public ?N $peer = null; public static ?N $saved = null; public function __construct(public string $name, public bool $save = false) {}
    public function __destruct() { echo "destruct {$this->name} peer={$this->peer?->name}\n"; if ($this->save) { N::$saved = $this; } } }
function make(bool $save): void { $a = new N('a', $save); $b = new N('b'); $a->peer = $b; $b->peer = $a; }
make(false);
echo 'freed=', gc_collect_cycles(), "\n";
make(true);
echo 'freed=', gc_collect_cycles(), "\n";
echo 'saved ', N::$saved->name, ' ', N::$saved->peer->name, "\n";
N::$saved = null;
echo 'freed=', gc_collect_cycles(), "\n";
class T { public $self; public function __destruct() { throw new RuntimeException('from dtor'); } }
function mkT(): void { $t = new T(); $t->self = $t; }
mkT();
try { gc_collect_cycles(); echo "no throw\n"; } catch (RuntimeException $e) { echo 'caught ', $e->getMessage(), "\n"; }
echo "end\n";
